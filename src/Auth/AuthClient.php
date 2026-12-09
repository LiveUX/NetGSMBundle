<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Auth;

use DateTimeImmutable;
use JsonException;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\AuthErrorCode;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Http\RateLimitInfo;
use LiveUX\NetgsmBundle\Http\RecordedRequest;
use LiveUX\NetgsmBundle\Http\RequestRecorderInterface;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Implements Netgsm Authorization API v3 token issuance and refresh with RFC 9457 Problem parsing.
 */
final readonly class AuthClient implements AuthClientInterface
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private ?ClockInterface $clock = null,
        private ?RequestRecorderInterface $recorder = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function refreshToken(AccountConfig $account, string $refreshToken): Token
    {
        $trimmedToken = trim($refreshToken);
        if ($trimmedToken === '') {
            throw new ConfigurationException(sprintf('Netgsm refresh_token / api_key cannot be empty for account "%s".', $account->name));
        }

        return $this->requestToken(
            account: $account,
            path: '/token/refresh',
            payload: ['refresh_token' => $trimmedToken],
            redactedRequest: ['refresh_token' => '[REDACTED]'],
            extraSecrets: [$trimmedToken],
        );
    }

    public function issueToken(AccountConfig $account, string $username, string $password, string $scope = 'sms'): Token
    {
        $trimmedUsername = trim($username);
        $trimmedScope = trim($scope);

        if ($trimmedUsername === '' || trim($password) === '') {
            throw new ConfigurationException(sprintf('Netgsm username and password cannot be empty for account "%s".', $account->name));
        }

        if ($trimmedScope === '') {
            throw new ConfigurationException(sprintf('Netgsm OAuth scope cannot be empty for account "%s".', $account->name));
        }

        return $this->requestToken(
            account: $account,
            path: '/token',
            payload: [
                'username' => $trimmedUsername,
                'password' => $password,
                'scope' => $trimmedScope,
            ],
            redactedRequest: [
                'username' => $trimmedUsername,
                'password' => '[REDACTED]',
                'scope' => $trimmedScope,
            ],
            extraSecrets: [$password],
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $redactedRequest
     * @param list<string>         $extraSecrets
     */
    private function requestToken(
        AccountConfig $account,
        string $path,
        array $payload,
        array $redactedRequest,
        array $extraSecrets = [],
    ): Token {
        $url = rtrim($account->getEffectiveAuthBaseUrl(), '/') . '/' . ltrim($path, '/');
        $startedAt = microtime(true);
        $now = $this->now();
        $jsonBody = $this->encodePayload($payload);

        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => [
                    'Accept' => 'application/json, application/problem+json',
                    'Content-Type' => 'application/json',
                ],
                'body' => $jsonBody,
                'timeout' => $account->timeout,
            ]);

            $statusCode = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $rawBody = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            $durationMs = (microtime(true) - $startedAt) * 1000.0;
            $safeMessage = SecretRedactor::scrubText($e->getMessage(), $account, $extraSecrets);
            $safePrevious = $safeMessage === $e->getMessage() ? $e : null;
            $this->recordTelemetry($account, $path, 0, $durationMs, $now, false, null, 'TRANSPORT_ERROR', $safeMessage, null, $redactedRequest, null);

            throw new TransportException(sprintf('Netgsm Auth API transport error on POST %s: %s', $path, $safeMessage), 0, $safePrevious);
        }

        $durationMs = (microtime(true) - $startedAt) * 1000.0;
        $rateLimit = RateLimitInfo::fromResponseHeaders($headers, $now);

        try {
            $decoded = $this->decodeJsonBody($account, $rawBody, $statusCode, $path, $extraSecrets);
        } catch (TransportException $e) {
            $this->recordTelemetry($account, $path, $statusCode, $durationMs, $now, false, $this->extractHeader($headers, 'x-thread-id'), 'INVALID_JSON', $e->getMessage(), $rateLimit, $redactedRequest, null);

            throw $e;
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $this->handleErrorResponse($account, $path, $statusCode, $durationMs, $now, $decoded, $headers, $rateLimit, $redactedRequest, $extraSecrets);
        }

        try {
            $token = Token::fromApiResponse($decoded, $now);
        } catch (TransportException $e) {
            $this->recordTelemetry($account, $path, $statusCode, $durationMs, $now, false, $this->extractHeader($headers, 'x-thread-id'), 'INVALID_TOKEN_RESPONSE', $e->getMessage(), $rateLimit, $redactedRequest, null);

            throw $e;
        }

        $this->recordTelemetry(
            $account,
            $path,
            $statusCode,
            $durationMs,
            $now,
            true,
            $this->extractHeader($headers, 'x-thread-id'),
            null,
            null,
            $rateLimit,
            $redactedRequest,
            [
                'token_type' => $token->tokenType,
                'expires_in' => $token->expiresIn,
                'scope' => $token->scope,
                'user_id' => $token->userId,
                'sub_user_id' => $token->subUserId,
                'access_token' => '[REDACTED]',
                'refresh_token' => '[REDACTED]',
            ],
        );

        return $token;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encodePayload(array $payload): string
    {
        try {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new TransportException('Failed to encode Netgsm Auth request body as JSON.', 0, $e);
        }
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @param array<array<string>>    $headers
     * @param array<string, mixed>    $redactedRequest
     * @param list<string>            $extraSecrets
     */
    private function handleErrorResponse(
        AccountConfig $account,
        string $path,
        int $statusCode,
        float $durationMs,
        DateTimeImmutable $now,
        array $decoded,
        array $headers,
        ?RateLimitInfo $rateLimit,
        array $redactedRequest,
        array $extraSecrets = [],
    ): never {
        $exception = $this->buildAuthenticationException($account, $statusCode, $decoded, $headers, $rateLimit, $extraSecrets);
        $this->recordTelemetry(
            $account,
            $path,
            $statusCode,
            $durationMs,
            $now,
            false,
            $exception->requestId,
            $exception->rawErrorCode,
            $exception->getMessage(),
            $rateLimit,
            $redactedRequest,
            $this->recorder !== null && $this->recorder->isEnabled() ? SecretRedactor::redactObject($decoded, $account, $extraSecrets) : null,
        );
        $this->logger?->warning('Netgsm Auth API rejected token request.', [
            'account' => $account->name,
            'sandbox' => $account->sandbox,
            'endpoint' => $path,
            'status' => $statusCode,
            'code' => $exception->rawErrorCode,
            'request_id' => $exception->requestId,
        ]);

        throw $exception;
    }

    /**
     * @param list<string> $extraSecrets
     *
     * @return array<array-key, mixed>
     */
    private function decodeJsonBody(AccountConfig $account, string $rawBody, int $statusCode, string $path, array $extraSecrets = []): array
    {
        if (trim($rawBody) === '') {
            return [];
        }

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            if ($statusCode >= 400) {
                return ['detail' => mb_substr(SecretRedactor::scrubText(trim($rawBody), $account, $extraSecrets), 0, 500, 'UTF-8')];
            }

            throw new TransportException(sprintf('Netgsm Auth API returned invalid JSON (HTTP %d) on POST %s.', $statusCode, $path), $statusCode, $e);
        }

        if (!is_array($decoded)) {
            if ($statusCode >= 400) {
                return ['detail' => mb_substr(SecretRedactor::scrubText(trim($rawBody), $account, $extraSecrets), 0, 500, 'UTF-8')];
            }

            throw new TransportException(sprintf('Netgsm Auth API returned unexpected JSON payload type (HTTP %d) on POST %s.', $statusCode, $path), $statusCode);
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<array<string>>    $headers
     * @param list<string>            $extraSecrets
     */
    private function buildAuthenticationException(
        AccountConfig $account,
        int $statusCode,
        array $data,
        array $headers,
        ?RateLimitInfo $rateLimit,
        array $extraSecrets = [],
    ): AuthenticationException {
        $rawCode = $this->nullableString($data['code'] ?? null);
        $rawTitle = $this->nullableString($data['title'] ?? null);
        $rawDetail = $this->nullableString($data['detail'] ?? null);
        $rawOauthDesc = $this->nullableString($data['error_description'] ?? null);

        $title = $rawTitle !== null ? SecretRedactor::scrubText($rawTitle, $account, $extraSecrets) : null;
        $detail = $rawDetail !== null ? SecretRedactor::scrubText($rawDetail, $account, $extraSecrets) : null;
        $oauthErrorDescription = $rawOauthDesc !== null ? SecretRedactor::scrubText($rawOauthDesc, $account, $extraSecrets) : null;

        $requestId = $this->nullableString($data['request_id'] ?? null) ?? $this->extractHeader($headers, 'x-thread-id');
        $retryAfter = PayloadCaster::toNullableInt($data['retry_after'] ?? null) ?? $rateLimit?->retryAfterSeconds;

        $summary = $detail ?? $title ?? sprintf('Netgsm authentication failed with HTTP %d', $statusCode);
        if ($rawCode !== null) {
            $summary = sprintf('[%s] %s', $rawCode, $summary);
        }

        return new AuthenticationException(
            message: $summary,
            httpStatus: $statusCode,
            errorCode: $rawCode !== null ? AuthErrorCode::tryFrom($rawCode) : null,
            rawErrorCode: $rawCode,
            requestId: $requestId,
            problemType: $this->nullableString($data['type'] ?? null),
            title: $title,
            detail: $detail,
            instance: $this->nullableString($data['instance'] ?? null),
            oauthError: $this->nullableString($data['error'] ?? null),
            oauthErrorDescription: $oauthErrorDescription,
            errors: $this->normalizeValidationErrors($data['errors'] ?? null, $account, $extraSecrets),
            deniedScopes: $this->normalizeStringList($data['denied_scopes'] ?? null),
            retryAfter: $retryAfter,
            rateLimit: $rateLimit,
        );
    }

    /**
     * @param list<string> $extraSecrets
     *
     * @return array<string, list<string>>
     */
    private function normalizeValidationErrors(mixed $raw, AccountConfig $account, array $extraSecrets): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $field => $messages) {
            if (!is_string($field) || !is_array($messages)) {
                continue;
            }
            $result[$field] = array_map(
                static fn (string $msg): string => SecretRedactor::scrubText($msg, $account, $extraSecrets),
                $this->normalizeStringList($messages),
            );
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $item) {
            if (is_scalar($item)) {
                $items[] = (string) $item;
            }
        }

        return $items;
    }

    private function nullableString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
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
        string $path,
        int $statusCode,
        float $durationMs,
        DateTimeImmutable $now,
        bool $successful,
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
            api: 'auth',
            method: 'POST',
            endpoint: $path,
            statusCode: $statusCode,
            durationMs: round($durationMs, 2),
            occurredAt: $now,
            successful: $successful,
            jobId: null,
            requestId: $requestId,
            errorCode: $errorCode,
            errorMessage: $errorMessage,
            rateLimit: $rateLimit,
            requestSummary: $requestSummary,
            responseSummary: $responseSummary,
        ));
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock !== null ? $this->clock->now() : new DateTimeImmutable();
    }
}
