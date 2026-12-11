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
use LiveUX\NetgsmBundle\Http\HttpTransportHelper;
use LiveUX\NetgsmBundle\Http\RateLimitInfo;
use LiveUX\NetgsmBundle\Http\RecordedRequest;
use LiveUX\NetgsmBundle\Http\RequestRecorderInterface;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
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

    public function refreshToken(AccountConfig $account, #[SensitiveParameter] string $refreshToken): Token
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

    public function issueToken(
        AccountConfig $account,
        string $username,
        #[SensitiveParameter]
        string $password,
        string $scope = 'sms',
    ): Token {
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
        #[SensitiveParameter]
        array $payload,
        array $redactedRequest,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): Token {
        $url = rtrim($account->getEffectiveAuthBaseUrl(), '/') . '/' . HttpTransportHelper::assertSafePath($path, 'Auth');
        $telemetryEnabled = HttpTransportHelper::isTelemetryEnabled($this->recorder);
        $startedAt = $telemetryEnabled ? microtime(true) : 0.0;
        $now = HttpTransportHelper::now($this->clock);
        $jsonBody = $this->encodePayload($payload);

        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => [
                    'Accept' => 'application/json, application/problem+json',
                    'Content-Type' => 'application/json',
                ],
                'body' => $jsonBody,
                'buffer' => false,
                'max_redirects' => 0,
                'timeout' => $account->timeout,
                'max_duration' => HttpTransportHelper::defaultMaxDuration($account->timeout),
            ]);

            $statusCode = $response->getStatusCode();
            $headers = ($telemetryEnabled || $statusCode < 200 || $statusCode >= 300) ? $response->getHeaders(false) : [];
            $rawBody = HttpTransportHelper::readBoundedResponse(
                $this->httpClient,
                $response,
                $account->timeout,
                HttpTransportHelper::MAX_AUTH_RESPONSE_BYTES,
                'Auth',
                'POST',
                $path,
            );
        } catch (TransportExceptionInterface $e) {
            $durationMs = $telemetryEnabled ? (microtime(true) - $startedAt) * 1000.0 : 0.0;
            $safeMessage = SecretRedactor::scrubText($e->getMessage(), $account, $extraSecrets);
            $safePrevious = $safeMessage === $e->getMessage() ? $e : null;
            $this->recordTelemetry($account, $path, 0, $durationMs, $now, false, null, 'TRANSPORT_ERROR', $safeMessage, null, $redactedRequest, null);

            throw new TransportException(sprintf('Netgsm Auth API transport error on POST %s: %s', $path, $safeMessage), 0, $safePrevious);
        }

        $durationMs = $telemetryEnabled ? (microtime(true) - $startedAt) * 1000.0 : 0.0;
        $rateLimit = ($telemetryEnabled || $statusCode < 200 || $statusCode >= 300)
            ? RateLimitInfo::fromResponseHeaders($headers, $now)
            : null;

        try {
            $decoded = HttpTransportHelper::decodeJsonBody($rawBody, $statusCode, 'POST', $path, 'Auth', 'detail', $account, $extraSecrets, allowEmpty2xx: true);
        } catch (TransportException $e) {
            $headers = $headers !== [] ? $headers : $response->getHeaders(false);
            $rateLimit ??= RateLimitInfo::fromResponseHeaders($headers, $now);
            $this->recordTelemetry($account, $path, $statusCode, $durationMs, $now, false, HttpTransportHelper::extractHeader($headers, 'x-thread-id'), 'INVALID_JSON', $e->getMessage(), $rateLimit, $redactedRequest, null);

            throw $e;
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $this->handleErrorResponse($account, $path, $statusCode, $durationMs, $now, $decoded, $headers, $rateLimit, $redactedRequest, $extraSecrets);
        }

        try {
            $token = Token::fromApiResponse($decoded, $now);
        } catch (TransportException $e) {
            $headers = $headers !== [] ? $headers : $response->getHeaders(false);
            $rateLimit ??= RateLimitInfo::fromResponseHeaders($headers, $now);
            $this->recordTelemetry($account, $path, $statusCode, $durationMs, $now, false, HttpTransportHelper::extractHeader($headers, 'x-thread-id'), 'INVALID_TOKEN_RESPONSE', $e->getMessage(), $rateLimit, $redactedRequest, null);

            throw $e;
        }

        if ($telemetryEnabled) {
            $this->recordTelemetry(
                $account,
                $path,
                $statusCode,
                $durationMs,
                $now,
                true,
                HttpTransportHelper::extractHeader($headers, 'x-thread-id'),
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
        }

        return $token;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encodePayload(#[SensitiveParameter] array $payload): string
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
        #[SensitiveParameter]
        array $decoded,
        array $headers,
        ?RateLimitInfo $rateLimit,
        array $redactedRequest,
        #[SensitiveParameter]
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
            HttpTransportHelper::isTelemetryEnabled($this->recorder) ? SecretRedactor::redactObject($decoded, $account, $extraSecrets) : null,
        );
        $this->logger?->warning('Netgsm Auth API rejected token request.', [
            'account' => $account->name,
            'sandbox' => $account->sandbox,
            'endpoint' => $path,
            'status' => $statusCode,
            'code' => SecretRedactor::sanitizeLogScalar($exception->rawErrorCode, $account, 120, $extraSecrets),
            'request_id' => SecretRedactor::sanitizeLogScalar($exception->requestId, $account, 120, $extraSecrets),
        ]);

        throw $exception;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<array<string>>    $headers
     * @param list<string>            $extraSecrets
     */
    private function buildAuthenticationException(
        AccountConfig $account,
        int $statusCode,
        #[SensitiveParameter]
        array $data,
        array $headers,
        ?RateLimitInfo $rateLimit,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): AuthenticationException {
        $rawCode = PayloadCaster::toTrimmedStringOrNull($data['code'] ?? null);
        $rawTitle = PayloadCaster::toTrimmedStringOrNull($data['title'] ?? null);
        $rawDetail = PayloadCaster::toTrimmedStringOrNull($data['detail'] ?? null);
        $rawOauthDesc = PayloadCaster::toTrimmedStringOrNull($data['error_description'] ?? null);

        $title = $rawTitle !== null ? SecretRedactor::scrubText($rawTitle, $account, $extraSecrets) : null;
        $detail = $rawDetail !== null ? SecretRedactor::scrubText($rawDetail, $account, $extraSecrets) : null;
        $oauthErrorDescription = $rawOauthDesc !== null ? SecretRedactor::scrubText($rawOauthDesc, $account, $extraSecrets) : null;

        $requestId = PayloadCaster::toTrimmedStringOrNull($data['request_id'] ?? null) ?? HttpTransportHelper::extractHeader($headers, 'x-thread-id');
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
            problemType: PayloadCaster::toTrimmedStringOrNull($data['type'] ?? null),
            title: $title,
            detail: $detail,
            instance: PayloadCaster::toTrimmedStringOrNull($data['instance'] ?? null),
            oauthError: PayloadCaster::toTrimmedStringOrNull($data['error'] ?? null),
            oauthErrorDescription: $oauthErrorDescription,
            errors: $this->normalizeValidationErrors($data['errors'] ?? null, $account, $extraSecrets),
            deniedScopes: PayloadCaster::toStringList($data['denied_scopes'] ?? null),
            retryAfter: $retryAfter,
            rateLimit: $rateLimit,
        );
    }

    /**
     * @param list<string> $extraSecrets
     *
     * @return array<string, list<string>>
     */
    private function normalizeValidationErrors(mixed $raw, AccountConfig $account, #[SensitiveParameter] array $extraSecrets): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $scrubber = SecretRedactor::createScrubber($account, $extraSecrets);
        $result = [];
        foreach ($raw as $field => $messages) {
            if (!is_string($field) || !is_array($messages)) {
                continue;
            }
            $result[$field] = array_map($scrubber, PayloadCaster::toStringList($messages));
        }

        return $result;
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
}
