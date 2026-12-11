<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use DateTimeImmutable;
use Exception;
use JsonException;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\ApiErrorCode;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\ConflictException;
use LiveUX\NetgsmBundle\Exception\ForbiddenException;
use LiveUX\NetgsmBundle\Exception\InsufficientCreditException;
use LiveUX\NetgsmBundle\Exception\NotFoundException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Exception\ValidationException;
use LiveUX\NetgsmBundle\Sms\Response\ApiViolation;
use LiveUX\NetgsmBundle\Sms\Response\RejectedMessage;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Production HTTP transport for Netgsm SMS API v3.
 *
 * Enforces all Netgsm API v3 protocol rules:
 * - Bearer JWT authentication via {@see TokenManagerInterface}
 * - Automatic single token refresh + retry upon HTTP 401 `UNAUTHENTICATED`
 * - Uncompressed JSON request payloads (`Content-Type: application/json`)
 * - Proper RFC 3986 query string encoding (`%2B` for `+03:00` offsets, exploded repeated array keys)
 * - Typed `ApiError` exception hierarchy preserving `requestId`, `violations`, `rejectedItems`, and `Retry-After`
 */
final readonly class NetgsmHttpClient implements NetgsmHttpClientInterface
{
    private const string HEADER_NAME_PATTERN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/';

    /** @var array<string, true> */
    private const array RESERVED_HEADERS = [
        'accept' => true,
        'content-length' => true,
        'content-type' => true,
        'host' => true,
        'transfer-encoding' => true,
    ];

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
        array $query = [],
        #[SensitiveParameter]
        ?array $body = null,
        array $headers = [],
    ): array {
        HttpTransportHelper::assertSafePath($path, 'SMS');
        $accessToken = $this->tokenManager->getAccessToken($account);
        $canRetryOnUnauthorized = !$account->hasStaticAccessToken() && ($account->hasApiKey() || $account->hasCredentials());

        return $this->sendWithRetry($account, strtoupper($method), $path, $query, $body, $headers, $accessToken, $canRetryOnUnauthorized);
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $headers
     * @param list<string>              $previousSecrets
     *
     * @return array<string, mixed>
     */
    private function sendWithRetry(
        AccountConfig $account,
        string $method,
        string $path,
        array $query,
        #[SensitiveParameter]
        ?array $body,
        array $headers,
        #[SensitiveParameter]
        string $accessToken,
        bool $allowUnauthorizedRetry,
        #[SensitiveParameter]
        array $previousSecrets = [],
    ): array {
        $url = $this->buildUrl($account->getEffectiveSmsBaseUrl(), $path, $query);
        $options = $this->buildRequestOptions($account, $accessToken, $body, $headers);
        $telemetryEnabled = HttpTransportHelper::isTelemetryEnabled($this->recorder);
        $startedAt = $telemetryEnabled ? microtime(true) : 0.0;
        $now = $telemetryEnabled ? HttpTransportHelper::now($this->clock) : null;
        $extraSecrets = $telemetryEnabled ? $this->collectExtraSecrets($path, $body, $accessToken, $previousSecrets) : null;
        $requestSummary = $telemetryEnabled ? $this->summarizeRequest($account, $path, $query, $body, $extraSecrets ?? []) : null;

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
                'SMS',
                $method,
                $path,
            );
        } catch (TransportExceptionInterface $e) {
            $resolvedSecrets = $extraSecrets ?? $this->collectExtraSecrets($path, $body, $accessToken, $previousSecrets);
            $this->handleTransportException($account, $method, $path, $startedAt, $now, $telemetryEnabled, $requestSummary, $resolvedSecrets, $e);
        }

        if ($statusCode >= 200 && $statusCode < 300 && !$telemetryEnabled) {
            /** @var array<string, mixed> $fastDecoded */
            $fastDecoded = HttpTransportHelper::decodeJsonBody($rawBody, $statusCode, $method, $path, 'SMS', 'message', $account, allowEmpty2xx: true);

            return $fastDecoded;
        }

        $resolvedNow = $now ?? HttpTransportHelper::now($this->clock);
        $resolvedSecrets = $extraSecrets ?? $this->collectExtraSecrets($path, $body, $accessToken, $previousSecrets);
        $durationMs = $telemetryEnabled ? (microtime(true) - $startedAt) * 1000.0 : 0.0;
        $rateLimit = RateLimitInfo::fromResponseHeaders($responseHeaders, $resolvedNow);

        if ($statusCode === 401 && $allowUnauthorizedRetry) {
            return $this->retryAfterUnauthorized($account, $method, $path, $query, $body, $headers, $accessToken, $durationMs, $resolvedNow, $responseHeaders, $rateLimit, $requestSummary, $resolvedSecrets);
        }

        $decoded = $this->decodeResponseOrRecordFailure($account, $rawBody, $statusCode, $method, $path, $durationMs, $resolvedNow, $responseHeaders, $rateLimit, $requestSummary, $resolvedSecrets);

        if ($statusCode < 200 || $statusCode >= 300) {
            $this->handleErrorResponse($account, $method, $path, $statusCode, $durationMs, $resolvedNow, $decoded, $responseHeaders, $rateLimit, $requestSummary, $resolvedSecrets);
        }

        $jobId = is_string($decoded['jobId'] ?? null) ? $decoded['jobId'] : null;
        $this->recordTelemetry(
            $account,
            $method,
            $path,
            $statusCode,
            $durationMs,
            $resolvedNow,
            true,
            $jobId,
            HttpTransportHelper::extractHeader($responseHeaders, 'x-thread-id'),
            null,
            null,
            $rateLimit,
            $requestSummary,
            $this->summarizeResponse($account, $decoded, $resolvedSecrets),
        );

        return $decoded;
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
            $this->recordTelemetry($account, $method, $path, 0, $durationMs, $now ?? HttpTransportHelper::now($this->clock), false, null, null, 'TRANSPORT_ERROR', $safeMessage, null, $requestSummary, null);
        }

        throw new TransportException(sprintf('Netgsm SMS API transport error on %s %s: %s', $method, $path, $safeMessage), 0, $safePrevious);
    }

    /**
     * @param array<string, mixed>         $query
     * @param array<string, mixed>|null    $body
     * @param array<string, string>        $headers
     * @param array<array<string>>         $responseHeaders
     * @param array<array-key, mixed>|null $requestSummary
     * @param list<string>                 $extraSecrets
     *
     * @return array<string, mixed>
     */
    private function retryAfterUnauthorized(
        AccountConfig $account,
        string $method,
        string $path,
        array $query,
        #[SensitiveParameter]
        ?array $body,
        array $headers,
        #[SensitiveParameter]
        string $accessToken,
        float $durationMs,
        DateTimeImmutable $now,
        array $responseHeaders,
        ?RateLimitInfo $rateLimit,
        ?array $requestSummary,
        #[SensitiveParameter]
        array $extraSecrets,
    ): array {
        $this->recordTelemetry($account, $method, $path, 401, $durationMs, $now, false, null, HttpTransportHelper::extractHeader($responseHeaders, 'x-thread-id'), ApiErrorCode::UNAUTHENTICATED->value, 'HTTP 401; refreshing token and retrying once.', $rateLimit, $requestSummary, null);
        $this->logger?->info('Netgsm SMS API returned 401; refreshing token and retrying request once.', [
            'account' => $account->name,
            'method' => $method,
            'path' => $path,
        ]);
        $freshAccessToken = $this->tokenManager->refreshAfterUnauthorized($account, $accessToken);

        return $this->sendWithRetry($account, $method, $path, $query, $body, $headers, $freshAccessToken, false, $extraSecrets);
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
        float $durationMs,
        DateTimeImmutable $now,
        array $responseHeaders,
        ?RateLimitInfo $rateLimit,
        ?array $requestSummary,
        #[SensitiveParameter]
        array $extraSecrets,
    ): array {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = HttpTransportHelper::decodeJsonBody($rawBody, $statusCode, $method, $path, 'SMS', 'message', $account, $extraSecrets, allowEmpty2xx: true);

            return $decoded;
        } catch (TransportException $e) {
            $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $now, false, null, HttpTransportHelper::extractHeader($responseHeaders, 'x-thread-id'), 'INVALID_JSON', $e->getMessage(), $rateLimit, $requestSummary, null);

            throw $e;
        }
    }

    /**
     * @param array<string, mixed>|null $body
     * @param list<string>              $previousSecrets
     *
     * @return list<string>
     */
    private function collectExtraSecrets(
        string $path,
        #[SensitiveParameter]
        ?array $body,
        #[SensitiveParameter]
        string $accessToken,
        #[SensitiveParameter]
        array $previousSecrets,
    ): array {
        $secrets = [...$previousSecrets, $accessToken];

        if ($body !== null) {
            $normalizedPath = '/' . ltrim($path, '/');
            if ($normalizedPath === '/send/otp' && is_string($body['text'] ?? null)) {
                $otpText = trim($body['text']);
                if ($otpText !== '') {
                    $secrets[] = $otpText;
                }
            } elseif (str_starts_with($normalizedPath, '/webhooks/')) {
                if (is_string($body['headers'] ?? null)) {
                    $colonPos = strpos($body['headers'], ':');
                    if ($colonPos !== false) {
                        $headerSecret = trim(substr($body['headers'], $colonPos + 1));
                        if (strlen($headerSecret) >= 4) {
                            $secrets[] = $headerSecret;
                        }
                    }
                }
                if (is_string($body['url'] ?? null)) {
                    foreach (SecretRedactor::extractUrlSecrets($body['url']) as $urlSecret) {
                        $secrets[] = $urlSecret;
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($secrets, static fn (string $s): bool => $s !== '')));
    }

    /**
     * @param array<array-key, mixed>      $decoded
     * @param array<array<string>>         $responseHeaders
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
        array $responseHeaders,
        ?RateLimitInfo $rateLimit,
        ?array $requestSummary,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): never {
        $threadId = HttpTransportHelper::extractHeader($responseHeaders, 'x-thread-id');
        $exception = $this->createApiException($account, $statusCode, $decoded, $threadId, $rateLimit, $extraSecrets);
        $this->recordTelemetry(
            $account,
            $method,
            $path,
            $statusCode,
            $durationMs,
            $now,
            false,
            null,
            $exception->requestId,
            $exception->rawErrorCode,
            $exception->getMessage(),
            $rateLimit,
            $requestSummary,
            HttpTransportHelper::isTelemetryEnabled($this->recorder) ? $this->summarizeErrorResponse($account, $decoded, $extraSecrets) : null,
        );
        $this->logger?->warning('Netgsm SMS API returned an error response.', [
            'account' => $account->name,
            'sandbox' => $account->sandbox,
            'method' => $method,
            'path' => $path,
            'status' => $statusCode,
            'code' => SecretRedactor::sanitizeLogScalar($exception->rawErrorCode),
            'request_id' => SecretRedactor::sanitizeLogScalar($exception->requestId),
        ]);

        throw $exception;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function buildUrl(string $baseUrl, string $path, array $query): string
    {
        $url = rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
        if ($query === []) {
            return $url;
        }

        $pairs = [];
        foreach ($query as $key => $value) {
            if ($value === null) {
                continue;
            }

            if (is_array($value)) {
                $encodedKey = rawurlencode($key);
                foreach ($value as $item) {
                    if ($item !== null && is_scalar($item)) {
                        $pairs[] = $encodedKey . '=' . rawurlencode($this->stringifyQueryValue($item));
                    }
                }
                continue;
            }

            if (is_scalar($value)) {
                $pairs[] = rawurlencode($key) . '=' . rawurlencode($this->stringifyQueryValue($value));
            }
        }

        return $pairs === [] ? $url : $url . '?' . implode('&', $pairs);
    }

    private function stringifyQueryValue(bool|int|float|string $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_float($value) && !is_finite($value)) {
            throw new ConfigurationException('Netgsm SMS query parameter float value must be finite.');
        }

        return (string) $value;
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $extraHeaders
     *
     * @return array<string, mixed>
     */
    private function buildRequestOptions(
        AccountConfig $account,
        #[SensitiveParameter]
        string $accessToken,
        #[SensitiveParameter]
        ?array $body,
        array $extraHeaders,
    ): array {
        $requestHeaders = [];
        foreach ($extraHeaders as $name => $value) {
            $trimmedName = trim((string) $name);
            if ($trimmedName === '' || preg_match(self::HEADER_NAME_PATTERN, $trimmedName) !== 1) {
                throw new ConfigurationException(sprintf('Invalid Netgsm SMS HTTP header name "%s".', SecretRedactor::sanitizeLogScalar((string) $name) ?? ''));
            }

            $lowerName = strtolower($trimmedName);
            if ($lowerName === 'authorization') {
                continue;
            }
            if (isset(self::RESERVED_HEADERS[$lowerName])) {
                throw new ConfigurationException(sprintf('Netgsm SMS HTTP header "%s" is managed by the transport and cannot be overridden.', $trimmedName));
            }

            if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
                throw new ConfigurationException(sprintf('Netgsm SMS HTTP header "%s" value contains forbidden control characters.', $trimmedName));
            }

            $requestHeaders[$trimmedName] = $value;
        }

        $requestHeaders['Accept'] = 'application/json';
        $requestHeaders['Authorization'] = 'Bearer ' . $accessToken;

        $options = [
            'headers' => $requestHeaders,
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
                throw new TransportException('Failed to encode Netgsm SMS request body as JSON.', 0, $e);
            }
        }

        return $options;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $extraSecrets
     */
    private function createApiException(
        AccountConfig $account,
        int $statusCode,
        array $data,
        ?string $threadId,
        ?RateLimitInfo $rateLimit,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): ApiException|AuthenticationException {
        $rawCode = PayloadCaster::toNullableString($data['code'] ?? null, trim: true);
        $codeEnum = $rawCode !== null ? ApiErrorCode::tryFrom($rawCode) : null;
        $rawApiMessage = PayloadCaster::toTrimmedStringOrNull($data['message'] ?? null)
            ?? sprintf('Netgsm SMS API request failed with HTTP %d.', $statusCode);
        $apiMessage = SecretRedactor::scrubText($rawApiMessage, $account, $extraSecrets);
        $requestId = PayloadCaster::toTrimmedStringOrNull($data['requestId'] ?? null) ?? $threadId;

        $timestamp = $this->parseTimestamp($data['timestamp'] ?? null);
        $violations = $this->parseViolations($data['violations'] ?? null, $account, $extraSecrets);
        $rejectedItems = $this->parseRejectedItems($data['rejectedItems'] ?? null);
        $rejectedTruncated = PayloadCaster::toBool($data['rejectedItemsTruncated'] ?? null, false);
        $retryAfter = $rateLimit?->retryAfterSeconds;
        $formattedMessage = $rawCode !== null ? sprintf('[%s] %s', $rawCode, $apiMessage) : $apiMessage;

        if ($statusCode === 401 || $codeEnum === ApiErrorCode::UNAUTHENTICATED) {
            return new AuthenticationException($formattedMessage, $statusCode, null, $rawCode ?? ApiErrorCode::UNAUTHENTICATED->value, $requestId, null, null, $apiMessage, null, null, null, [], [], $retryAfter, $rateLimit);
        }

        $exceptionClass = $this->resolveApiExceptionClass($statusCode, $codeEnum);

        return new $exceptionClass($formattedMessage, $statusCode, $codeEnum, $rawCode, $apiMessage, $requestId, $timestamp, $violations, $rejectedItems, $rejectedTruncated, $retryAfter, $rateLimit);
    }

    /**
     * @return class-string<ApiException>
     */
    private function resolveApiExceptionClass(int $statusCode, ?ApiErrorCode $codeEnum): string
    {
        if ($codeEnum === ApiErrorCode::RATE_LIMITED || $statusCode === 429) {
            return RateLimitException::class;
        }
        if ($codeEnum === ApiErrorCode::INSUFFICIENT_CREDIT) {
            return InsufficientCreditException::class;
        }
        if ($statusCode === 403 || $codeEnum === ApiErrorCode::FORBIDDEN || $codeEnum === ApiErrorCode::E_SIGNATURE_REQUIRED) {
            return ForbiddenException::class;
        }
        if ($statusCode === 404 || $codeEnum === ApiErrorCode::NOT_FOUND) {
            return NotFoundException::class;
        }
        if ($statusCode === 409 || $codeEnum === ApiErrorCode::ALREADY_EXISTS) {
            return ConflictException::class;
        }
        if ($statusCode === 400 || $statusCode === 422) {
            return ValidationException::class;
        }

        return ApiException::class;
    }

    private function parseTimestamp(mixed $raw): ?DateTimeImmutable
    {
        try {
            return DateTimeFormatter::parseNullableIso8601($raw);
        } catch (Exception) {
            return null;
        }
    }

    /**
     * @param list<string> $extraSecrets
     *
     * @return list<ApiViolation>
     */
    private function parseViolations(
        mixed $raw,
        AccountConfig $account,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): array {
        if (!is_array($raw)) {
            return [];
        }

        $scrubber = SecretRedactor::createScrubber($account, $extraSecrets);
        $items = [];
        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $violation = ApiViolation::fromArray($entry);
                $items[] = new ApiViolation($violation->field, $scrubber($violation->message));
            }
        }

        return $items;
    }

    /**
     * @return list<RejectedMessage>
     */
    private function parseRejectedItems(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $items[] = RejectedMessage::fromArray($entry);
            }
        }

        return $items;
    }

    /**
     * Produces a redacted telemetry summary without capturing plaintext OTP codes, webhook secrets, or huge batch payloads.
     *
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     * @param list<string>              $extraSecrets
     *
     * @return array<array-key, mixed>
     */
    private function summarizeRequest(
        AccountConfig $account,
        string $path,
        array $query,
        #[SensitiveParameter]
        ?array $body,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): array {
        $summary = [];
        if ($query !== []) {
            $summary['query'] = SecretRedactor::redactObject($query, $account, $extraSecrets);
        }
        if ($body === null) {
            return $summary;
        }

        $compactedBody = $body;
        foreach (['messages', 'templates', 'contacts', 'numbers', 'recipients'] as $listKey) {
            if (isset($compactedBody[$listKey]) && is_array($compactedBody[$listKey])) {
                $compactedBody[$listKey] = sprintf('[%d %s]', count($compactedBody[$listKey]), $listKey);
            }
        }

        $normalizedPath = '/' . ltrim($path, '/');
        if ($normalizedPath === '/send/otp' && isset($compactedBody['text'])) {
            $compactedBody['text'] = '[REDACTED OTP]';
        } elseif (($normalizedPath === '/directory/send' || $normalizedPath === '/length') && is_string($compactedBody['text'] ?? null)) {
            $compactedBody['text'] = sprintf('[%d chars]', mb_strlen($compactedBody['text'], 'UTF-8'));
        } elseif (str_starts_with($normalizedPath, '/webhooks/') && is_string($compactedBody['url'] ?? null)) {
            $compactedBody['url'] = SecretRedactor::redactUrlQuery($compactedBody['url']);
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
    private function summarizeErrorResponse(
        AccountConfig $account,
        array $decoded,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): array {
        $compacted = $decoded;
        $notes = [];

        foreach (['rejectedItems', 'violations'] as $listKey) {
            if (isset($compacted[$listKey]) && is_array($compacted[$listKey]) && count($compacted[$listKey]) > 20) {
                $total = count($compacted[$listKey]);
                $compacted[$listKey] = array_slice($compacted[$listKey], 0, 20);
                $notes[$listKey . '_profiler_note'] = sprintf('Showing 20 of %d items', $total);
            }
        }

        $safe = SecretRedactor::redactObject($compacted, $account, $extraSecrets);
        foreach ($notes as $noteKey => $noteValue) {
            $safe[$noteKey] = $noteValue;
        }

        return $safe;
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
        foreach (['jobId', 'status', 'accepted', 'rejected', 'count', 'total', 'parts', 'length', 'fits', 'review', 'added', 'removed'] as $key) {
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
        ?string $jobId,
        ?string $requestId,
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
            api: 'sms',
            method: $method,
            endpoint: $path,
            statusCode: $statusCode,
            durationMs: round($durationMs, 2),
            occurredAt: $now,
            successful: $successful,
            jobId: $jobId,
            requestId: $requestId,
            errorCode: $errorCode,
            errorMessage: $errorMessage,
            rateLimit: $rateLimit,
            requestSummary: $requestSummary,
            responseSummary: $responseSummary,
        ));
    }
}
