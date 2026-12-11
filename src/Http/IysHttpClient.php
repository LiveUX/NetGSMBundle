<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use Closure;
use DateTimeImmutable;
use JsonException;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\ConflictException;
use LiveUX\NetgsmBundle\Exception\ForbiddenException;
use LiveUX\NetgsmBundle\Exception\NotFoundException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Exception\ValidationException;
use LiveUX\NetgsmBundle\Sms\Response\ApiViolation;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Production HTTP transport for Netgsm IYS API v1 (`https://ext-api.netgsm.com.tr/iys/v1`).
 */
final readonly class IysHttpClient implements IysHttpClientInterface
{
    private const string REQUEST_ID_PATTERN = '/^[A-Za-z0-9._-]{8,64}$/';

    /** @var list<int> */
    private const array IYS_AUTH_ERROR_CODES = [50, 51, 52, 53];

    public function __construct(
        private HttpClientInterface $httpClient,
        private TokenManagerInterface $tokenManager,
        private ?RequestRecorderInterface $recorder = null,
        private ?LoggerInterface $logger = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function request(
        AccountConfig $account,
        string $method,
        string $path,
        #[SensitiveParameter]
        array $query = [],
        #[SensitiveParameter]
        ?array $body = null,
        ?string $requestId = null,
    ): array {
        HttpTransportHelper::assertSafePath($path, 'IYS');

        if ($account->sandbox && $account->iysBaseUrl === null) {
            throw new ConfigurationException(sprintf('Netgsm IYS API v1 does not have a Sandbox environment. Account "%s" has sandbox=true; use a live account or configure "iys_base_url" explicitly.', $account->name));
        }

        $validatedRequestId = $this->validateRequestId($requestId);
        $scope = $account->iysScope;
        $accessToken = $this->tokenManager->getAccessToken($account, $scope);
        $canRetry = !$account->hasStaticAccessToken() && ($account->hasApiKey($scope) || $account->hasCredentials());

        return $this->sendWithRetry($account, $scope, strtoupper($method), $path, $query, $body, $validatedRequestId, $accessToken, $canRetry);
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     * @param list<string>              $previousSecrets
     *
     * @return array<string, mixed>
     */
    private function sendWithRetry(
        AccountConfig $account,
        string $scope,
        string $method,
        string $path,
        #[SensitiveParameter]
        array $query,
        #[SensitiveParameter]
        ?array $body,
        ?string $requestId,
        #[SensitiveParameter]
        string $accessToken,
        bool $allowRetry,
        #[SensitiveParameter]
        array $previousSecrets = [],
    ): array {
        $url = $this->buildUrl($account->getEffectiveIysBaseUrl(), $path, $query);
        $options = $this->buildRequestOptions($account, $accessToken, $body, $requestId);
        $telemetryEnabled = HttpTransportHelper::isTelemetryEnabled($this->recorder);
        [$startedAt, $now, $extraSecrets, $requestSummary] = $this->initTelemetryContext($telemetryEnabled, $account, $query, $body, $accessToken, $previousSecrets);

        try {
            $response = $this->httpClient->request($method, $url, $options);
            $statusCode = $response->getStatusCode();
            $responseHeaders = ($telemetryEnabled || $statusCode < 200 || $statusCode >= 300)
                ? $response->getHeaders(false)
                : [];
            $rawBody = HttpTransportHelper::readBoundedResponse(
                $this->httpClient,
                $response,
                $account->timeout,
                HttpTransportHelper::MAX_API_RESPONSE_BYTES,
                'IYS',
                $method,
                $path,
            );
        } catch (TransportExceptionInterface $e) {
            $resolvedSecrets = $extraSecrets ?? $this->collectExtraSecrets($body, $accessToken, $previousSecrets);
            $this->handleTransportException($account, $method, $path, $startedAt, $now, $telemetryEnabled, $requestSummary, $resolvedSecrets, $e);
        }

        $decodeSecrets = $extraSecrets ?? ($statusCode >= 400 ? $this->collectExtraSecrets($body, $accessToken, $previousSecrets) : []);
        $decoded = $this->decodeResponseOrRecordFailure($account, $rawBody, $statusCode, $method, $path, $startedAt, $now, $telemetryEnabled, $responseHeaders, $requestSummary, $decodeSecrets);
        [$errorCodeInt, $envelopeSuccess] = $this->evaluateEnvelope($statusCode, $decoded);

        if ($statusCode >= 200 && $statusCode < 300 && $envelopeSuccess && !$telemetryEnabled) {
            return $decoded;
        }

        $resolvedHeaders = $responseHeaders !== [] ? $responseHeaders : $response->getHeaders(false);
        $resolvedNow = $now ?? HttpTransportHelper::now($this->clock);
        $resolvedSecrets = $extraSecrets ?? $this->collectExtraSecrets($body, $accessToken, $previousSecrets);
        $durationMs = $telemetryEnabled ? (microtime(true) - $startedAt) * 1000.0 : 0.0;
        $threadId = HttpTransportHelper::extractHeader($resolvedHeaders, 'x-thread-id');
        $rateLimit = RateLimitInfo::fromResponseHeaders($resolvedHeaders, $resolvedNow);

        if ($allowRetry && $this->isAuthFailure($statusCode, $errorCodeInt)) {
            return $this->retryAfterAuthFailure($account, $scope, $method, $path, $query, $body, $requestId, $accessToken, $statusCode, $errorCodeInt, $durationMs, $resolvedNow, $threadId, $rateLimit, $requestSummary, $resolvedSecrets);
        }

        if ($statusCode < 200 || $statusCode >= 300 || !$envelopeSuccess) {
            $this->handleErrorResponse($account, $method, $path, $statusCode, $durationMs, $resolvedNow, $decoded, $errorCodeInt, $threadId, $rateLimit, $requestSummary, $telemetryEnabled, $resolvedSecrets);
        }

        $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $resolvedNow, true, $threadId, null, null, $rateLimit, $requestSummary, $this->summarizeResponse($account, $decoded, $resolvedSecrets));

        return $decoded;
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     * @param list<string>              $previousSecrets
     *
     * @return array{0: float, 1: ?DateTimeImmutable, 2: ?list<string>, 3: ?array<array-key, mixed>}
     */
    private function initTelemetryContext(
        bool $telemetryEnabled,
        AccountConfig $account,
        #[SensitiveParameter]
        array $query,
        #[SensitiveParameter]
        ?array $body,
        #[SensitiveParameter]
        string $accessToken,
        #[SensitiveParameter]
        array $previousSecrets,
    ): array {
        if (!$telemetryEnabled) {
            return [0.0, null, null, null];
        }

        $extraSecrets = $this->collectExtraSecrets($body, $accessToken, $previousSecrets);

        return [
            microtime(true),
            HttpTransportHelper::now($this->clock),
            $extraSecrets,
            $this->summarizeRequest($account, $query, $body, $extraSecrets),
        ];
    }

    /**
     * @param array<string, mixed>         $query
     * @param array<string, mixed>|null    $body
     * @param array<array-key, mixed>|null $requestSummary
     * @param list<string>                 $extraSecrets
     *
     * @return array<string, mixed>
     */
    private function retryAfterAuthFailure(
        AccountConfig $account,
        string $scope,
        string $method,
        string $path,
        #[SensitiveParameter]
        array $query,
        #[SensitiveParameter]
        ?array $body,
        ?string $requestId,
        #[SensitiveParameter]
        string $accessToken,
        int $statusCode,
        ?int $errorCodeInt,
        float $durationMs,
        DateTimeImmutable $now,
        ?string $threadId,
        ?RateLimitInfo $rateLimit,
        ?array $requestSummary,
        #[SensitiveParameter]
        array $extraSecrets,
    ): array {
        $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $now, false, $threadId, $errorCodeInt !== null ? (string) $errorCodeInt : '401', 'IYS auth failure; refreshing token and retrying once.', $rateLimit, $requestSummary, null);
        $freshToken = $this->tokenManager->refreshAfterUnauthorized($account, $accessToken, $scope);

        return $this->sendWithRetry($account, $scope, $method, $path, $query, $body, $requestId, $freshToken, false, $extraSecrets);
    }

    /**
     * @param array<array-key, mixed>|null $requestSummary
     * @param list<string>                 $extraSecrets
     */
    private function handleTransportException(
        AccountConfig $account,
        string $method,
        string $path,
        float $startedAt,
        ?DateTimeImmutable $now,
        bool $telemetryEnabled,
        ?array $requestSummary,
        #[SensitiveParameter]
        array $extraSecrets,
        TransportExceptionInterface $e,
    ): never {
        $safeMessage = SecretRedactor::scrubText($e->getMessage(), $account, $extraSecrets);
        $safePrevious = $safeMessage === $e->getMessage() ? $e : null;
        if ($telemetryEnabled) {
            $durationMs = (microtime(true) - $startedAt) * 1000.0;
            $this->recordTelemetry($account, $method, $path, 0, $durationMs, $now ?? HttpTransportHelper::now($this->clock), false, null, 'TRANSPORT_ERROR', $safeMessage, null, $requestSummary, null);
        }

        throw new TransportException(sprintf('Netgsm IYS API transport error on %s %s: %s', $method, $path, $safeMessage), 0, $safePrevious);
    }

    /**
     * @param array<array<string>>         $responseHeaders
     * @param array<array-key, mixed>|null $requestSummary
     * @param list<string>                 $extraSecrets
     *
     * @return array<string, mixed>
     */
    private function decodeResponseOrRecordFailure(
        AccountConfig $account,
        #[SensitiveParameter]
        string $rawBody,
        int $statusCode,
        string $method,
        string $path,
        float $startedAt,
        ?DateTimeImmutable $now,
        bool $telemetryEnabled,
        array $responseHeaders,
        ?array $requestSummary,
        #[SensitiveParameter]
        array $extraSecrets,
    ): array {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = HttpTransportHelper::decodeJsonBody($rawBody, $statusCode, $method, $path, 'IYS', 'message', $account, $extraSecrets, allowEmpty2xx: true);

            return $decoded;
        } catch (TransportException $e) {
            if ($telemetryEnabled) {
                $durationMs = (microtime(true) - $startedAt) * 1000.0;
                $resolvedNow = $now ?? HttpTransportHelper::now($this->clock);
                $threadId = HttpTransportHelper::extractHeader($responseHeaders, 'x-thread-id');
                $rateLimit = RateLimitInfo::fromResponseHeaders($responseHeaders, $resolvedNow);
                $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $resolvedNow, false, $threadId, 'INVALID_JSON', $e->getMessage(), $rateLimit, $requestSummary, null);
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @return array{0: ?int, 1: bool}
     */
    private function evaluateEnvelope(int $statusCode, array $decoded): array
    {
        $errorCodeInt = PayloadCaster::toNullableInt($decoded['errorCode'] ?? null);
        $hasErrorCode = $errorCodeInt !== null && $errorCodeInt !== 0;
        $defaultSuccess = $statusCode >= 200 && $statusCode < 300 && !$hasErrorCode;
        $envelopeSuccess = PayloadCaster::toBool($decoded['success'] ?? $defaultSuccess, false) && !$hasErrorCode;

        return [$errorCodeInt, $envelopeSuccess];
    }

    private function isAuthFailure(int $statusCode, ?int $errorCodeInt): bool
    {
        return $statusCode === 401 || ($errorCodeInt !== null && in_array($errorCodeInt, self::IYS_AUTH_ERROR_CODES, true));
    }

    /**
     * @param array<array-key, mixed>      $decoded
     * @param array<array-key, mixed>|null $requestSummary
     * @param list<string>                 $extraSecrets
     */
    private function handleErrorResponse(
        AccountConfig $account,
        string $method,
        string $path,
        int $statusCode,
        float $durationMs,
        DateTimeImmutable $now,
        array $decoded,
        ?int $errorCodeInt,
        ?string $threadId,
        ?RateLimitInfo $rateLimit,
        ?array $requestSummary,
        bool $telemetryEnabled,
        #[SensitiveParameter]
        array $extraSecrets,
    ): never {
        $exception = $this->createException($account, $statusCode, $decoded, $errorCodeInt, $threadId, $rateLimit, $extraSecrets);
        $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $now, false, $threadId, $exception->rawErrorCode, $exception->getMessage(), $rateLimit, $requestSummary, $telemetryEnabled ? $this->summarizeResponse($account, $decoded, $extraSecrets) : null);
        $this->logger?->warning('Netgsm IYS API returned an error response.', [
            'account' => $account->name,
            'method' => $method,
            'path' => $path,
            'status' => $statusCode,
            'error_code' => SecretRedactor::sanitizeLogScalar($exception->rawErrorCode),
            'thread_id' => SecretRedactor::sanitizeLogScalar($threadId),
        ]);

        throw $exception;
    }

    /**
     * @param array<string, mixed>|null $body
     * @param list<string>              $previousSecrets
     *
     * @return list<string>
     */
    private function collectExtraSecrets(
        #[SensitiveParameter]
        ?array $body,
        #[SensitiveParameter]
        string $accessToken,
        #[SensitiveParameter]
        array $previousSecrets,
    ): array {
        $secrets = [...$previousSecrets, $accessToken];
        if ($body !== null) {
            if (is_string($body['headers'] ?? null)) {
                $colonPos = strpos($body['headers'], ':');
                if ($colonPos !== false) {
                    $headerSecret = trim(substr($body['headers'], $colonPos + 1));
                    if (strlen($headerSecret) >= 4) {
                        $secrets[] = $headerSecret;
                    }
                }
            }
            foreach (['webhookUrl', 'url'] as $urlField) {
                if (is_string($body[$urlField] ?? null)) {
                    foreach (SecretRedactor::extractUrlSecrets($body[$urlField]) as $urlSecret) {
                        $secrets[] = $urlSecret;
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($secrets, static fn (string $s): bool => $s !== '')));
    }

    private function validateRequestId(?string $requestId): ?string
    {
        if ($requestId === null) {
            return null;
        }

        $trimmed = trim($requestId);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match(self::REQUEST_ID_PATTERN, $trimmed) !== 1) {
            throw new ConfigurationException('Netgsm IYS X-Request-Id header must match /^[A-Za-z0-9._-]{8,64}$/.');
        }

        return $trimmed;
    }

    /**
     * Encodes flat and 2-level `data[i][field]` bulk consent query arrays without recursive `http_build_query` overhead.
     *
     * @param array<string, mixed> $query
     */
    private function buildUrl(
        string $baseUrl,
        string $path,
        #[SensitiveParameter]
        array $query,
    ): string {
        $url = rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
        if ($query === []) {
            return $url;
        }

        $pairs = [];
        foreach ($query as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (is_scalar($value)) {
                $pairs[] = rawurlencode($key) . '=' . rawurlencode($this->stringifyScalar($value));
                continue;
            }
            if (is_array($value)) {
                $encodedRoot = rawurlencode($key);
                /** @var array<int|string, string> $encodedSubKeys */
                $encodedSubKeys = [];
                foreach ($value as $index => $row) {
                    if ($row === null) {
                        continue;
                    }
                    $encodedIndex = is_int($index) ? (string) $index : rawurlencode((string) $index);
                    if (is_scalar($row)) {
                        $pairs[] = $encodedRoot . '%5B' . $encodedIndex . '%5D=' . rawurlencode($this->stringifyScalar($row));
                        continue;
                    }
                    if (!is_array($row)) {
                        return $this->fallbackBuildUrl($url, $query);
                    }
                    $rowPrefix = $encodedRoot . '%5B' . $encodedIndex . '%5D%5B';
                    foreach ($row as $subKey => $subVal) {
                        if ($subVal === null) {
                            continue;
                        }
                        if (!is_scalar($subVal)) {
                            return $this->fallbackBuildUrl($url, $query);
                        }
                        $encodedSubKey = $encodedSubKeys[$subKey] ??= (is_int($subKey) ? (string) $subKey : rawurlencode((string) $subKey));
                        $pairs[] = $rowPrefix . $encodedSubKey . '%5D=' . rawurlencode($this->stringifyScalar($subVal));
                    }
                }
                continue;
            }

            return $this->fallbackBuildUrl($url, $query);
        }

        return $pairs === [] ? $url : $url . '?' . implode('&', $pairs);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function fallbackBuildUrl(string $url, array $query): string
    {
        $encoded = http_build_query($query, '', '&', \PHP_QUERY_RFC3986);

        return $encoded === '' ? $url : $url . '?' . $encoded;
    }

    private function stringifyScalar(bool|int|float|string $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_float($value) && !is_finite($value)) {
            throw new ConfigurationException('Netgsm IYS query parameter float value must be finite.');
        }

        return (string) $value;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function buildRequestOptions(
        AccountConfig $account,
        #[SensitiveParameter]
        string $accessToken,
        #[SensitiveParameter]
        ?array $body,
        ?string $requestId,
    ): array {
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $accessToken,
        ];

        if ($requestId !== null) {
            $headers['X-Request-Id'] = $requestId;
        }

        $options = [
            'headers' => $headers,
            'buffer' => false,
            'max_redirects' => 0,
            'timeout' => $account->timeout,
            'max_duration' => HttpTransportHelper::defaultMaxDuration($account->timeout),
        ];

        if ($body !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            try {
                $options['body'] = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            } catch (JsonException $e) {
                throw new TransportException('Failed to encode Netgsm IYS request body as JSON.', 0, $e);
            }
        }

        return $options;
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @param list<string>            $extraSecrets
     */
    private function createException(
        AccountConfig $account,
        int $statusCode,
        array $decoded,
        ?int $errorCodeInt,
        ?string $threadId,
        ?RateLimitInfo $rateLimit,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): ApiException|AuthenticationException {
        $rawCode = $errorCodeInt !== null ? (string) $errorCodeInt : null;
        $rawApiMessage = is_string($decoded['message'] ?? null) && trim($decoded['message']) !== ''
            ? trim($decoded['message'])
            : sprintf('Netgsm IYS API error (HTTP %d).', $statusCode);
        $apiMessage = SecretRedactor::scrubText($rawApiMessage, $account, $extraSecrets);
        $formatted = $rawCode !== null ? sprintf('[IYS:%s] %s', $rawCode, $apiMessage) : $apiMessage;
        $violations = $this->parseViolations($decoded['data'] ?? null, $account, $extraSecrets);
        $retryAfter = $rateLimit?->retryAfterSeconds;

        if ($statusCode === 401 || ($errorCodeInt !== null && in_array($errorCodeInt, self::IYS_AUTH_ERROR_CODES, true))) {
            return new AuthenticationException($formatted, $statusCode, null, $rawCode ?? '401', $threadId, null, null, $apiMessage, null, null, null, [], [], $retryAfter, $rateLimit);
        }
        if ($statusCode === 429 || $errorCodeInt === 150) {
            return new RateLimitException($formatted, $statusCode, null, $rawCode, $apiMessage, $threadId, null, $violations, [], false, $retryAfter, $rateLimit);
        }
        if ($statusCode === 403 || in_array($errorCodeInt, [60, 61, 63], true)) {
            return new ForbiddenException($formatted, $statusCode, null, $rawCode, $apiMessage, $threadId, null, $violations, [], false, $retryAfter, $rateLimit);
        }
        if ($statusCode === 404 || $errorCodeInt === 81) {
            return new NotFoundException($formatted, $statusCode, null, $rawCode, $apiMessage, $threadId, null, $violations, [], false, $retryAfter, $rateLimit);
        }
        if ($statusCode === 409 || $errorCodeInt === 130) {
            return new ConflictException($formatted, $statusCode, null, $rawCode, $apiMessage, $threadId, null, $violations, [], false, $retryAfter, $rateLimit);
        }
        if ($statusCode === 400 || $statusCode === 422 || in_array($errorCodeInt, [70, 120], true)) {
            return new ValidationException($formatted, $statusCode, null, $rawCode, $apiMessage, $threadId, null, $violations, [], false, $retryAfter, $rateLimit);
        }

        return new ApiException($formatted, $statusCode, null, $rawCode, $apiMessage, $threadId, null, $violations, [], false, $retryAfter, $rateLimit);
    }

    /**
     * Parses both `data.errors` field maps and `data.erroritem` bulk-item violation entries.
     *
     * @param list<string> $extraSecrets
     *
     * @return list<ApiViolation>
     */
    private function parseViolations(
        mixed $data,
        AccountConfig $account,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): array {
        if (!is_array($data)) {
            return [];
        }

        $scrubber = SecretRedactor::createScrubber($account, $extraSecrets);
        $violations = [];
        if (is_array($data['errors'] ?? null)) {
            foreach ($data['errors'] as $field => $messages) {
                $this->appendViolationMessages($violations, (string) $field, $messages, $scrubber);
            }
        }

        if (is_array($data['erroritem'] ?? null)) {
            foreach ($data['erroritem'] as $idx => $item) {
                if (is_array($item)) {
                    $itemIndex = PayloadCaster::toNullableString($item['index'] ?? null, trim: true) ?? (string) $idx;
                    $field = PayloadCaster::toNullableString($item['field'] ?? null, trim: true);
                    $message = PayloadCaster::toNullableString($item['message'] ?? $item['error'] ?? null, trim: true);
                    if ($message !== null) {
                        $label = $field !== null ? sprintf('items[%s].%s', $itemIndex, $field) : sprintf('items[%s]', $itemIndex);
                        $violations[] = new ApiViolation($label, $scrubber($message));
                        continue;
                    }
                    foreach ($item as $subField => $subMsg) {
                        if ($subField === 'index') {
                            continue;
                        }
                        $this->appendViolationMessages($violations, sprintf('items[%s].%s', $itemIndex, (string) $subField), $subMsg, $scrubber);
                    }
                } elseif (is_scalar($item)) {
                    $violations[] = new ApiViolation(sprintf('erroritem[%s]', (string) $idx), $scrubber(PayloadCaster::toString($item)));
                }
            }
        }

        return $violations;
    }

    /**
     * @param list<ApiViolation>      $violations
     * @param Closure(string): string $scrubber
     */
    private function appendViolationMessages(
        array &$violations,
        string $field,
        mixed $messages,
        Closure $scrubber,
    ): void {
        if (is_array($messages)) {
            foreach ($messages as $msg) {
                if (is_scalar($msg)) {
                    $violations[] = new ApiViolation($field, $scrubber(PayloadCaster::toString($msg)));
                }
            }
        } elseif (is_scalar($messages)) {
            $violations[] = new ApiViolation($field, $scrubber(PayloadCaster::toString($messages)));
        }
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     * @param list<string>              $extraSecrets
     *
     * @return array<array-key, mixed>
     */
    private function summarizeRequest(
        AccountConfig $account,
        #[SensitiveParameter]
        array $query,
        #[SensitiveParameter]
        ?array $body,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): array {
        $summary = [];
        if ($query !== []) {
            $compactedQuery = $query;
            if (isset($compactedQuery['data']) && is_array($compactedQuery['data'])) {
                $compactedQuery['data'] = sprintf('[%d items]', count($compactedQuery['data']));
            }
            $summary['query'] = SecretRedactor::redactObject($compactedQuery, $account, $extraSecrets);
        }
        if ($body === null) {
            return $summary;
        }

        $compactedBody = $body;
        foreach (['items', 'permissions'] as $listKey) {
            if (isset($compactedBody[$listKey]) && is_array($compactedBody[$listKey])) {
                $compactedBody[$listKey] = sprintf('[%d %s]', count($compactedBody[$listKey]), $listKey);
            }
        }
        foreach (['webhookUrl', 'url'] as $urlKey) {
            if (is_string($compactedBody[$urlKey] ?? null)) {
                $compactedBody[$urlKey] = SecretRedactor::redactUrlQuery($compactedBody[$urlKey]);
            }
        }
        $summary['body'] = SecretRedactor::redactObject($compactedBody, $account, $extraSecrets);

        return $summary;
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @param list<string>            $extraSecrets
     *
     * @return array<array-key, mixed>
     */
    private function summarizeResponse(
        AccountConfig $account,
        array $decoded,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): array {
        $summary = [];
        foreach (['success', 'errorCode', 'message', 'requestId'] as $key) {
            if (array_key_exists($key, $decoded)) {
                $summary[$key] = $decoded[$key];
            }
        }

        return SecretRedactor::redactObject($summary, $account, $extraSecrets);
    }

    /**
     * @param array<array-key, mixed>|null $requestSummary
     * @param array<array-key, mixed>|null $responseSummary
     */
    private function recordTelemetry(
        AccountConfig $account,
        string $method,
        string $path,
        int $statusCode,
        float $durationMs,
        DateTimeImmutable $now,
        bool $successful,
        ?string $threadId,
        ?string $errorCode,
        ?string $errorMessage,
        ?RateLimitInfo $rateLimit,
        ?array $requestSummary,
        ?array $responseSummary,
    ): void {
        if ($this->recorder === null || !$this->recorder->isEnabled()) {
            return;
        }

        $this->recorder->record(new RecordedRequest(
            account: $account->name,
            sandbox: $account->sandbox,
            api: 'iys',
            method: $method,
            endpoint: $path,
            statusCode: $statusCode,
            durationMs: round($durationMs, 2),
            occurredAt: $now,
            successful: $successful,
            jobId: null,
            requestId: $threadId,
            errorCode: $errorCode,
            errorMessage: $errorMessage,
            rateLimit: $rateLimit,
            requestSummary: $requestSummary,
            responseSummary: $responseSummary,
        ));
    }
}
