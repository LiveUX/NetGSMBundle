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
        array $headers = [],
    ): array {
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
        ?array $body,
        array $headers,
        string $accessToken,
        bool $allowUnauthorizedRetry,
        array $previousSecrets = [],
    ): array {
        $url = $this->buildUrl($account->getEffectiveSmsBaseUrl(), $path, $query);
        $options = $this->buildRequestOptions($account, $accessToken, $body, $headers);
        $startedAt = microtime(true);
        $now = $this->now();
        $extraSecrets = array_values(array_unique([...$previousSecrets, $accessToken]));
        $telemetryEnabled = $this->isTelemetryEnabled();
        $requestSummary = $telemetryEnabled ? $this->summarizeRequest($account, $path, $query, $body, $extraSecrets) : null;

        try {
            $response = $this->httpClient->request($method, $url, $options);
            $statusCode = $response->getStatusCode();
            $responseHeaders = $response->getHeaders(false);
            $rawBody = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            $durationMs = (microtime(true) - $startedAt) * 1000.0;
            $safeMessage = SecretRedactor::scrubText($e->getMessage(), $account, $extraSecrets);
            $safePrevious = $safeMessage === $e->getMessage() ? $e : null;
            $this->recordTelemetry($account, $method, $path, 0, $durationMs, $now, false, null, null, 'TRANSPORT_ERROR', $safeMessage, null, $requestSummary, null);

            throw new TransportException(sprintf('Netgsm SMS API transport error on %s %s: %s', $method, $path, $safeMessage), 0, $safePrevious);
        }

        $durationMs = (microtime(true) - $startedAt) * 1000.0;
        $rateLimit = RateLimitInfo::fromResponseHeaders($responseHeaders, $now);

        if ($statusCode === 401 && $allowUnauthorizedRetry) {
            $this->recordTelemetry($account, $method, $path, 401, $durationMs, $now, false, null, $this->extractHeader($responseHeaders, 'x-thread-id'), ApiErrorCode::UNAUTHENTICATED->value, 'HTTP 401; refreshing token and retrying once.', $rateLimit, $requestSummary, null);
            $this->logger?->info('Netgsm SMS API returned 401; refreshing token and retrying request once.', [
                'account' => $account->name,
                'method' => $method,
                'path' => $path,
            ]);
            $freshAccessToken = $this->tokenManager->refreshAfterUnauthorized($account, $accessToken);

            return $this->sendWithRetry($account, $method, $path, $query, $body, $headers, $freshAccessToken, false, $extraSecrets);
        }

        try {
            $decoded = $this->decodeResponseBody($account, $rawBody, $statusCode, $method, $path, $extraSecrets);
        } catch (TransportException $e) {
            $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $now, false, null, $this->extractHeader($responseHeaders, 'x-thread-id'), 'INVALID_JSON', $e->getMessage(), $rateLimit, $requestSummary, null);

            throw $e;
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $this->handleErrorResponse($account, $method, $path, $statusCode, $durationMs, $now, $decoded, $responseHeaders, $rateLimit, $requestSummary, $extraSecrets);
        }

        $jobId = is_string($decoded['jobId'] ?? null) ? $decoded['jobId'] : null;
        $this->recordTelemetry(
            $account,
            $method,
            $path,
            $statusCode,
            $durationMs,
            $now,
            true,
            $jobId,
            $this->extractHeader($responseHeaders, 'x-thread-id'),
            null,
            null,
            $rateLimit,
            $requestSummary,
            $telemetryEnabled ? $this->summarizeResponse($account, $decoded, $extraSecrets) : null,
        );

        return $decoded;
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
        array $extraSecrets = [],
    ): never {
        $threadId = $this->extractHeader($responseHeaders, 'x-thread-id');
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
            $this->isTelemetryEnabled() ? $this->summarizeErrorResponse($account, $decoded, $extraSecrets) : null,
        );
        $this->logger?->warning('Netgsm SMS API returned an error response.', [
            'account' => $account->name,
            'sandbox' => $account->sandbox,
            'method' => $method,
            'path' => $path,
            'status' => $statusCode,
            'code' => $exception->rawErrorCode,
            'request_id' => $exception->requestId,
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
                foreach ($value as $item) {
                    if ($item !== null && is_scalar($item)) {
                        $pairs[] = rawurlencode($key) . '=' . rawurlencode($this->stringifyQueryValue($item));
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
        string $accessToken,
        ?array $body,
        array $extraHeaders,
    ): array {
        $requestHeaders = [];
        foreach ($extraHeaders as $name => $value) {
            if (strtolower($name) === 'authorization') {
                continue;
            }
            $requestHeaders[$name] = $value;
        }

        $requestHeaders['Accept'] = 'application/json';
        $requestHeaders['Authorization'] = 'Bearer ' . $accessToken;

        $options = [
            'headers' => $requestHeaders,
            'timeout' => $account->timeout,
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
     * @param list<string> $extraSecrets
     *
     * @return array<string, mixed>
     */
    private function decodeResponseBody(AccountConfig $account, string $rawBody, int $statusCode, string $method, string $path, array $extraSecrets = []): array
    {
        if ($statusCode === 204 || trim($rawBody) === '') {
            return [];
        }

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            if ($statusCode >= 400) {
                return ['message' => mb_substr(SecretRedactor::scrubText(trim($rawBody), $account, $extraSecrets), 0, 500, 'UTF-8')];
            }

            throw new TransportException(sprintf('Netgsm SMS API returned invalid JSON (HTTP %d) on %s %s.', $statusCode, $method, $path), $statusCode, $e);
        }

        if (!is_array($decoded)) {
            if ($statusCode >= 400) {
                return ['message' => mb_substr(SecretRedactor::scrubText(trim($rawBody), $account, $extraSecrets), 0, 500, 'UTF-8')];
            }

            throw new TransportException(sprintf('Netgsm SMS API returned unexpected JSON payload type (HTTP %d) on %s %s.', $statusCode, $method, $path), $statusCode);
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $extraSecrets
     */
    private function createApiException(AccountConfig $account, int $statusCode, array $data, ?string $threadId, ?RateLimitInfo $rateLimit, array $extraSecrets = []): ApiException|AuthenticationException
    {
        $rawCode = PayloadCaster::toNullableString($data['code'] ?? null, trim: true);
        $codeEnum = $rawCode !== null ? ApiErrorCode::tryFrom($rawCode) : null;
        $rawApiMessage = is_string($data['message'] ?? null) && trim($data['message']) !== ''
            ? trim($data['message'])
            : sprintf('Netgsm SMS API request failed with HTTP %d.', $statusCode);
        $apiMessage = SecretRedactor::scrubText($rawApiMessage, $account, $extraSecrets);
        $requestId = is_string($data['requestId'] ?? null) && trim($data['requestId']) !== ''
            ? trim($data['requestId'])
            : $threadId;

        $timestamp = $this->parseTimestamp($data['timestamp'] ?? null);
        $violations = $this->parseViolations($data['violations'] ?? null, $account, $extraSecrets);
        $rejectedItems = $this->parseRejectedItems($data['rejectedItems'] ?? null);
        $rejectedTruncated = PayloadCaster::toBool($data['rejectedItemsTruncated'] ?? null, false);
        $retryAfter = $rateLimit?->retryAfterSeconds;
        $formattedMessage = $rawCode !== null ? sprintf('[%s] %s', $rawCode, $apiMessage) : $apiMessage;

        if ($statusCode === 401 || $codeEnum === ApiErrorCode::UNAUTHENTICATED) {
            return new AuthenticationException($formattedMessage, $statusCode, null, $rawCode ?? ApiErrorCode::UNAUTHENTICATED->value, $requestId, null, null, $apiMessage, null, null, null, [], [], $retryAfter, $rateLimit);
        }

        if ($codeEnum === ApiErrorCode::RATE_LIMITED || $statusCode === 429) {
            return new RateLimitException($formattedMessage, $statusCode, $codeEnum, $rawCode, $apiMessage, $requestId, $timestamp, $violations, $rejectedItems, $rejectedTruncated, $retryAfter, $rateLimit);
        }

        if ($codeEnum === ApiErrorCode::INSUFFICIENT_CREDIT) {
            return new InsufficientCreditException($formattedMessage, $statusCode, $codeEnum, $rawCode, $apiMessage, $requestId, $timestamp, $violations, $rejectedItems, $rejectedTruncated, $retryAfter, $rateLimit);
        }

        if ($statusCode === 403 || $codeEnum === ApiErrorCode::FORBIDDEN || $codeEnum === ApiErrorCode::E_SIGNATURE_REQUIRED) {
            return new ForbiddenException($formattedMessage, $statusCode, $codeEnum, $rawCode, $apiMessage, $requestId, $timestamp, $violations, $rejectedItems, $rejectedTruncated, $retryAfter, $rateLimit);
        }

        if ($statusCode === 404 || $codeEnum === ApiErrorCode::NOT_FOUND) {
            return new NotFoundException($formattedMessage, $statusCode, $codeEnum, $rawCode, $apiMessage, $requestId, $timestamp, $violations, $rejectedItems, $rejectedTruncated, $retryAfter, $rateLimit);
        }

        if ($statusCode === 409 || $codeEnum === ApiErrorCode::ALREADY_EXISTS) {
            return new ConflictException($formattedMessage, $statusCode, $codeEnum, $rawCode, $apiMessage, $requestId, $timestamp, $violations, $rejectedItems, $rejectedTruncated, $retryAfter, $rateLimit);
        }

        if ($statusCode === 400 || $statusCode === 422) {
            return new ValidationException($formattedMessage, $statusCode, $codeEnum, $rawCode, $apiMessage, $requestId, $timestamp, $violations, $rejectedItems, $rejectedTruncated, $retryAfter, $rateLimit);
        }

        return new ApiException($formattedMessage, $statusCode, $codeEnum, $rawCode, $apiMessage, $requestId, $timestamp, $violations, $rejectedItems, $rejectedTruncated, $retryAfter, $rateLimit);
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
    private function parseViolations(mixed $raw, AccountConfig $account, array $extraSecrets = []): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $violation = ApiViolation::fromArray($entry);
                $items[] = new ApiViolation($violation->field, SecretRedactor::scrubText($violation->message, $account, $extraSecrets));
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
    private function summarizeRequest(AccountConfig $account, string $path, array $query, ?array $body, array $extraSecrets = []): array
    {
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
    private function summarizeErrorResponse(AccountConfig $account, array $decoded, array $extraSecrets = []): array
    {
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
    private function summarizeResponse(AccountConfig $account, array $decoded, array $extraSecrets = []): array
    {
        $summary = [];
        foreach (['jobId', 'status', 'accepted', 'rejected', 'count', 'total', 'parts', 'length', 'fits', 'review', 'added', 'removed'] as $key) {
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

    private function isTelemetryEnabled(): bool
    {
        return $this->recorder !== null && $this->recorder->isEnabled();
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock !== null ? $this->clock->now() : new DateTimeImmutable();
    }
}
