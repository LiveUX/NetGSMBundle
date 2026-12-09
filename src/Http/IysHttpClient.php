<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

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
        array $query = [],
        ?array $body = null,
        ?string $requestId = null,
    ): array {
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
        array $query,
        ?array $body,
        ?string $requestId,
        string $accessToken,
        bool $allowRetry,
        array $previousSecrets = [],
    ): array {
        $url = $this->buildUrl($account->getEffectiveIysBaseUrl(), $path, $query);
        $options = $this->buildRequestOptions($account, $accessToken, $body, $requestId);
        $startedAt = microtime(true);
        $now = $this->now();
        $extraSecrets = array_values(array_unique([...$previousSecrets, $accessToken]));
        $telemetryEnabled = $this->isTelemetryEnabled();
        $requestSummary = $telemetryEnabled ? $this->summarizeRequest($account, $query, $body, $extraSecrets) : null;

        try {
            $response = $this->httpClient->request($method, $url, $options);
            $statusCode = $response->getStatusCode();
            $responseHeaders = $response->getHeaders(false);
            $rawBody = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            $durationMs = (microtime(true) - $startedAt) * 1000.0;
            $safeMessage = SecretRedactor::scrubText($e->getMessage(), $account, $extraSecrets);
            $safePrevious = $safeMessage === $e->getMessage() ? $e : null;
            $this->recordTelemetry($account, $method, $path, 0, $durationMs, $now, false, null, 'TRANSPORT_ERROR', $safeMessage, null, $requestSummary, null);

            throw new TransportException(sprintf('Netgsm IYS API transport error on %s %s: %s', $method, $path, $safeMessage), 0, $safePrevious);
        }

        $durationMs = (microtime(true) - $startedAt) * 1000.0;
        $threadId = $this->extractHeader($responseHeaders, 'x-thread-id');
        $rateLimit = RateLimitInfo::fromResponseHeaders($responseHeaders, $now);
        try {
            $decoded = $this->decodeJson($account, $rawBody, $statusCode, $method, $path, $extraSecrets);
        } catch (TransportException $e) {
            $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $now, false, $threadId, 'INVALID_JSON', $e->getMessage(), $rateLimit, $requestSummary, null);

            throw $e;
        }
        $errorCodeInt = $this->extractErrorCode($decoded);

        if ($allowRetry && ($statusCode === 401 || ($errorCodeInt !== null && in_array($errorCodeInt, self::IYS_AUTH_ERROR_CODES, true)))) {
            $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $now, false, $threadId, $errorCodeInt !== null ? (string) $errorCodeInt : '401', 'IYS auth failure; refreshing token and retrying once.', $rateLimit, $requestSummary, null);
            $freshToken = $this->tokenManager->refreshAfterUnauthorized($account, $accessToken, $scope);

            return $this->sendWithRetry($account, $scope, $method, $path, $query, $body, $requestId, $freshToken, false, $extraSecrets);
        }

        $hasErrorCode = $errorCodeInt !== null && $errorCodeInt !== 0;
        $defaultSuccess = $statusCode >= 200 && $statusCode < 300 && !$hasErrorCode;
        $envelopeSuccess = PayloadCaster::toBool($decoded['success'] ?? $defaultSuccess, false) && !$hasErrorCode;

        if ($statusCode < 200 || $statusCode >= 300 || !$envelopeSuccess) {
            $exception = $this->createException($account, $statusCode, $decoded, $errorCodeInt, $threadId, $rateLimit, $extraSecrets);
            $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $now, false, $threadId, $exception->rawErrorCode, $exception->getMessage(), $rateLimit, $requestSummary, $telemetryEnabled ? $this->summarizeResponse($account, $decoded, $extraSecrets) : null);
            $this->logger?->warning('Netgsm IYS API returned an error response.', [
                'account' => $account->name,
                'method' => $method,
                'path' => $path,
                'status' => $statusCode,
                'error_code' => $exception->rawErrorCode,
                'thread_id' => $threadId,
            ]);

            throw $exception;
        }

        $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $now, true, $threadId, null, null, $rateLimit, $requestSummary, $telemetryEnabled ? $this->summarizeResponse($account, $decoded, $extraSecrets) : null);

        return $decoded;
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
     * @param array<string, mixed> $query
     */
    private function buildUrl(string $baseUrl, string $path, array $query): string
    {
        $url = rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
        if ($query === []) {
            return $url;
        }

        $encoded = http_build_query($query, '', '&', \PHP_QUERY_RFC3986);

        return $encoded === '' ? $url : $url . '?' . $encoded;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function buildRequestOptions(
        AccountConfig $account,
        string $accessToken,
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
            'timeout' => $account->timeout,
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
     * @param list<string> $extraSecrets
     *
     * @return array<string, mixed>
     */
    private function decodeJson(AccountConfig $account, string $rawBody, int $statusCode, string $method, string $path, array $extraSecrets = []): array
    {
        if ($statusCode === 204 || trim($rawBody) === '') {
            return [];
        }

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            if ($statusCode >= 400) {
                return ['success' => false, 'message' => mb_substr(SecretRedactor::scrubText(trim($rawBody), $account, $extraSecrets), 0, 500, 'UTF-8')];
            }

            throw new TransportException(sprintf('Netgsm IYS API returned invalid JSON (HTTP %d) on %s %s.', $statusCode, $method, $path), $statusCode, $e);
        }

        if (!is_array($decoded)) {
            if ($statusCode >= 400) {
                return ['success' => false, 'message' => mb_substr(SecretRedactor::scrubText(trim($rawBody), $account, $extraSecrets), 0, 500, 'UTF-8')];
            }

            throw new TransportException(sprintf('Netgsm IYS API returned unexpected JSON payload type (HTTP %d) on %s %s.', $statusCode, $method, $path), $statusCode);
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function extractErrorCode(array $decoded): ?int
    {
        return PayloadCaster::toNullableInt($decoded['errorCode'] ?? null);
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
     * @param list<string> $extraSecrets
     *
     * @return list<ApiViolation>
     */
    private function parseViolations(mixed $data, AccountConfig $account, array $extraSecrets = []): array
    {
        if (!is_array($data) || !is_array($data['errors'] ?? null)) {
            return [];
        }

        $violations = [];
        foreach ($data['errors'] as $field => $messages) {
            if (is_array($messages)) {
                foreach ($messages as $msg) {
                    if (is_scalar($msg)) {
                        $violations[] = new ApiViolation((string) $field, SecretRedactor::scrubText((string) $msg, $account, $extraSecrets));
                    }
                }
            } elseif (is_scalar($messages)) {
                $violations[] = new ApiViolation((string) $field, SecretRedactor::scrubText((string) $messages, $account, $extraSecrets));
            }
        }

        return $violations;
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     * @param list<string>              $extraSecrets
     *
     * @return array<array-key, mixed>
     */
    private function summarizeRequest(AccountConfig $account, array $query, ?array $body, array $extraSecrets = []): array
    {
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
        $summary['body'] = SecretRedactor::redactObject($compactedBody, $account, $extraSecrets);

        return $summary;
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @param list<string>            $extraSecrets
     *
     * @return array<array-key, mixed>
     */
    private function summarizeResponse(AccountConfig $account, array $decoded, array $extraSecrets = []): array
    {
        $summary = [];
        foreach (['success', 'errorCode', 'message', 'requestId'] as $key) {
            if (array_key_exists($key, $decoded)) {
                $summary[$key] = $decoded[$key];
            }
        }

        return SecretRedactor::redactObject($summary, $account, $extraSecrets);
    }

    /**
     * @param array<array<string>> $headers
     */
    private function extractHeader(array $headers, string $name): ?string
    {
        $values = $headers[$name] ?? null;

        return is_array($values) && isset($values[0]) && trim($values[0]) !== '' ? trim($values[0]) : null;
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

    private function isTelemetryEnabled(): bool
    {
        return $this->recorder !== null && $this->recorder->isEnabled();
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock !== null ? $this->clock->now() : new DateTimeImmutable();
    }
}
