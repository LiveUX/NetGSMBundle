<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use Closure;
use DateTimeImmutable;
use JsonException;
use LiveUX\NetgsmBundle\Config\AccountConfig;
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
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppMessageResponse;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Production HTTP transport for Netgsm WhatsApp Business API v1.
 */
final readonly class WhatsAppHttpClient implements WhatsAppHttpClientInterface
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private ?RequestRecorderInterface $recorder = null,
        private ?LoggerInterface $logger = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function requestJson(
        AccountConfig $account,
        string $method,
        string $path,
        #[SensitiveParameter]
        ?array $body = null,
    ): array {
        HttpTransportHelper::assertSafePath($path, 'WhatsApp');
        $this->assertAllowedAndCredentials($account);
        $headers = ['Accept' => 'application/json'];
        $rawBody = null;
        $extraSecrets = [];

        if ($body !== null) {
            $extraSecrets = $this->collectBodySecrets($body);

            $headers['Content-Type'] = 'application/json';
            try {
                $rawBody = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            } catch (JsonException $e) {
                throw new TransportException('Failed to encode Netgsm WhatsApp request body as JSON.', 0, $e);
            }
        }

        return $this->execute($account, strtoupper($method), $path, $headers, $rawBody, $extraSecrets);
    }

    public function requestMultipart(
        AccountConfig $account,
        string $path,
        #[SensitiveParameter]
        array $fields,
        array $files,
    ): array {
        HttpTransportHelper::assertSafePath($path, 'WhatsApp');
        $this->assertAllowedAndCredentials($account);
        $multipart = MultipartBodyBuilder::buildStreamable($fields, $files);

        try {
            return $this->execute(
                $account,
                'POST',
                $path,
                [
                    'Accept' => 'application/json',
                    'Content-Type' => $multipart['contentType'],
                ],
                $multipart['body'],
            );
        } finally {
            ($multipart['close'])();
        }
    }

    /**
     * @param array<string, string>           $headers
     * @param string|Closure(int):string|null $rawBody
     * @param list<string>                    $extraSecrets
     *
     * @return array<string, mixed>
     */
    private function execute(
        AccountConfig $account,
        string $method,
        string $path,
        array $headers,
        #[SensitiveParameter]
        string|Closure|null $rawBody,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): array {
        $url = rtrim($account->getEffectiveWhatsAppBaseUrl(), '/') . '/' . ltrim($path, '/');
        $options = [
            'auth_basic' => [(string) $account->username, (string) $account->password],
            'headers' => $headers,
            'buffer' => false,
            'max_redirects' => 0,
            'timeout' => $account->timeout,
            'max_duration' => HttpTransportHelper::defaultMaxDuration($account->timeout),
        ];
        if ($rawBody !== null) {
            $options['body'] = $rawBody;
        }

        $telemetryEnabled = HttpTransportHelper::isTelemetryEnabled($this->recorder);
        $startedAt = $telemetryEnabled ? microtime(true) : 0.0;
        $now = $telemetryEnabled ? HttpTransportHelper::now($this->clock) : null;

        try {
            $response = $this->httpClient->request($method, $url, $options);
            $statusCode = $response->getStatusCode();
            $responseHeaders = ($telemetryEnabled || $statusCode < 200 || $statusCode >= 300)
                ? $response->getHeaders(false)
                : [];
            $content = HttpTransportHelper::readBoundedResponse(
                $this->httpClient,
                $response,
                $account->timeout,
                HttpTransportHelper::MAX_API_RESPONSE_BYTES,
                'WhatsApp',
                $method,
                $path,
            );
        } catch (TransportExceptionInterface $e) {
            $this->handleTransportException($account, $method, $path, $startedAt, $now, $telemetryEnabled, $extraSecrets, $e);
        }

        $decoded = $this->decodeResponseOrRecordFailure($account, $content, $statusCode, $method, $path, $startedAt, $now, $telemetryEnabled, $responseHeaders, $extraSecrets);
        $envelopeFailed = $this->isEnvelopeFailure($decoded);
        if ($statusCode >= 200 && $statusCode < 300 && !$envelopeFailed && !$telemetryEnabled) {
            return $decoded;
        }

        $resolvedHeaders = $responseHeaders !== [] ? $responseHeaders : $response->getHeaders(false);
        $resolvedNow = $now ?? HttpTransportHelper::now($this->clock);
        $durationMs = $telemetryEnabled ? (microtime(true) - $startedAt) * 1000.0 : 0.0;
        $rateLimit = RateLimitInfo::fromResponseHeaders($resolvedHeaders, $resolvedNow);

        if ($statusCode < 200 || $statusCode >= 300 || $envelopeFailed) {
            $this->handleErrorResponse($account, $method, $path, $statusCode, $durationMs, $resolvedNow, $decoded, $rateLimit, $extraSecrets);
        }

        $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $resolvedNow, true, $this->extractMessageId($decoded), null, null, $rateLimit);

        return $decoded;
    }

    /**
     * @param list<string> $extraSecrets
     */
    private function handleTransportException(
        AccountConfig $account,
        string $method,
        string $path,
        float $startedAt,
        ?DateTimeImmutable $now,
        bool $telemetryEnabled,
        #[SensitiveParameter]
        array $extraSecrets,
        TransportExceptionInterface $e,
    ): never {
        $safeMessage = SecretRedactor::scrubText($e->getMessage(), $account, $extraSecrets);
        $safePrevious = $safeMessage === $e->getMessage() ? $e : null;
        if ($telemetryEnabled) {
            $durationMs = (microtime(true) - $startedAt) * 1000.0;
            $this->recordTelemetry($account, $method, $path, 0, $durationMs, $now ?? HttpTransportHelper::now($this->clock), false, null, 'TRANSPORT_ERROR', $safeMessage, null);
        }

        throw new TransportException(sprintf('Netgsm WhatsApp API transport error on %s %s: %s', $method, $path, $safeMessage), 0, $safePrevious);
    }

    /**
     * @param array<array<string>> $responseHeaders
     * @param list<string>         $extraSecrets
     *
     * @return array<string, mixed>
     */
    private function decodeResponseOrRecordFailure(
        AccountConfig $account,
        #[SensitiveParameter]
        string $content,
        int $statusCode,
        string $method,
        string $path,
        float $startedAt,
        ?DateTimeImmutable $now,
        bool $telemetryEnabled,
        array $responseHeaders,
        #[SensitiveParameter]
        array $extraSecrets,
    ): array {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = HttpTransportHelper::decodeJsonBody($content, $statusCode, $method, $path, 'WhatsApp', 'message', $account, $extraSecrets, allowEmpty2xx: true);

            return $decoded;
        } catch (TransportException $e) {
            if ($telemetryEnabled) {
                $durationMs = (microtime(true) - $startedAt) * 1000.0;
                $resolvedNow = $now ?? HttpTransportHelper::now($this->clock);
                $rateLimit = RateLimitInfo::fromResponseHeaders($responseHeaders, $resolvedNow);
                $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $resolvedNow, false, null, 'INVALID_JSON', $e->getMessage(), $rateLimit);
            }

            throw $e;
        }
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @param list<string>            $extraSecrets
     */
    private function handleErrorResponse(
        AccountConfig $account,
        string $method,
        string $path,
        int $statusCode,
        float $durationMs,
        DateTimeImmutable $now,
        array $decoded,
        ?RateLimitInfo $rateLimit,
        #[SensitiveParameter]
        array $extraSecrets,
    ): never {
        $exception = $this->createException($account, $statusCode, $decoded, $rateLimit, $extraSecrets);
        $this->recordTelemetry(
            $account,
            $method,
            $path,
            $statusCode,
            $durationMs,
            $now,
            false,
            null,
            $exception->rawErrorCode ?? (string) $statusCode,
            $exception->getMessage(),
            $rateLimit,
        );
        $this->logger?->warning('Netgsm WhatsApp API returned an error response.', [
            'account' => $account->name,
            'method' => $method,
            'path' => $path,
            'status' => $statusCode,
            'code' => SecretRedactor::sanitizeLogScalar($exception->rawErrorCode),
        ]);

        throw $exception;
    }

    private function assertAllowedAndCredentials(AccountConfig $account): void
    {
        if ($account->sandbox && $account->whatsappBaseUrl === null) {
            throw new ConfigurationException(sprintf('Netgsm WhatsApp Business API does not have a Sandbox environment. Account "%s" has sandbox=true; use a live account or configure "whatsapp_base_url" explicitly.', $account->name));
        }

        if (!$account->hasCredentials()) {
            throw new ConfigurationException(sprintf('Netgsm WhatsApp API requires "username" and "password" configured on account "%s".', $account->name));
        }
    }

    /**
     * Detects failure across Netgsm WhatsApp envelope variants (`status: false`, `success: false`, top-level `error`, and Meta Graph `data.error`).
     *
     * @param array<string, mixed> $decoded
     */
    private function isEnvelopeFailure(array $decoded): bool
    {
        foreach (['status', 'success'] as $flagKey) {
            if (array_key_exists($flagKey, $decoded) && $this->isFailureFlag($decoded[$flagKey])) {
                return true;
            }
        }

        if ($this->hasNonEmptyErrorField($decoded['error'] ?? null)) {
            return true;
        }

        if (is_array($decoded['data'] ?? null) && $this->hasNonEmptyErrorField($decoded['data']['error'] ?? null)) {
            return true;
        }

        return false;
    }

    private function isFailureFlag(mixed $flag): bool
    {
        if (is_bool($flag)) {
            return $flag === false;
        }
        if (is_int($flag)) {
            return $flag === 0;
        }
        if (is_string($flag)) {
            return in_array(strtolower(trim($flag)), ['false', '0', 'error', 'failed'], true);
        }

        return false;
    }

    private function hasNonEmptyErrorField(mixed $error): bool
    {
        if (is_string($error)) {
            return trim($error) !== '';
        }

        return is_array($error) && $error !== [];
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @param list<string>            $extraSecrets
     */
    private function createException(
        AccountConfig $account,
        int $statusCode,
        array $decoded,
        ?RateLimitInfo $rateLimit,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): ApiException|AuthenticationException {
        $dataError = is_array($decoded['data'] ?? null) ? ($decoded['data']['error'] ?? null) : null;
        $errorBlock = is_array($decoded['error'] ?? null)
            ? $decoded['error']
            : (is_array($dataError) ? $dataError : []);
        $nestedError = is_array($errorBlock['error'] ?? null) ? $errorBlock['error'] : $errorBlock;
        $rawCode = PayloadCaster::toNullableString($nestedError['code'] ?? ($decoded['code'] ?? null), trim: true);

        $rawMessage = PayloadCaster::toTrimmedStringOrNull($decoded['message'] ?? null)
            ?? PayloadCaster::toTrimmedStringOrNull($nestedError['message'] ?? null)
            ?? PayloadCaster::toTrimmedStringOrNull($decoded['error'] ?? null)
            ?? PayloadCaster::toTrimmedStringOrNull($dataError)
            ?? sprintf('Netgsm WhatsApp API error (HTTP %d).', $statusCode);

        $message = SecretRedactor::scrubText($rawMessage, $account, $extraSecrets);
        $formatted = $rawCode !== null ? sprintf('[WA:%s] %s', $rawCode, $message) : $message;
        $retryAfter = $rateLimit?->retryAfterSeconds;

        if ($statusCode === 401) {
            return new AuthenticationException($formatted, $statusCode, null, $rawCode ?? '401', null, null, null, $message, null, null, null, [], [], $retryAfter, $rateLimit);
        }
        if ($statusCode === 429) {
            return new RateLimitException($formatted, $statusCode, null, $rawCode, $message, null, null, [], [], false, $retryAfter, $rateLimit);
        }
        if ($statusCode === 402 || $rawCode === 'INSUFFICIENT_FUNDS') {
            return new InsufficientCreditException($formatted, $statusCode, null, $rawCode, $message, null, null, [], [], false, $retryAfter, $rateLimit);
        }
        if ($statusCode === 403) {
            return new ForbiddenException($formatted, $statusCode, null, $rawCode, $message, null, null, [], [], false, $retryAfter, $rateLimit);
        }
        if ($statusCode === 404) {
            return new NotFoundException($formatted, $statusCode, null, $rawCode, $message, null, null, [], [], false, $retryAfter, $rateLimit);
        }
        if ($statusCode === 409) {
            return new ConflictException($formatted, $statusCode, null, $rawCode, $message, null, null, [], [], false, $retryAfter, $rateLimit);
        }
        if ($statusCode === 400 || $statusCode === 422) {
            return new ValidationException($formatted, $statusCode, null, $rawCode, $message, null, null, [], [], false, $retryAfter, $rateLimit);
        }

        return new ApiException($formatted, $statusCode, null, $rawCode, $message, null, null, [], [], false, $retryAfter, $rateLimit);
    }

    /**
     * Extracts 2FA PINs, authentication template OTP parameters, and presigned media URL query tokens for error scrubbing.
     *
     * @param array<string, mixed> $body
     *
     * @return list<string>
     */
    private function collectBodySecrets(#[SensitiveParameter] array $body): array
    {
        $secrets = [];
        if (is_string($body['pin'] ?? null) && trim($body['pin']) !== '') {
            $secrets[] = trim($body['pin']);
        }

        foreach (['image', 'document', 'audio', 'video', 'sticker'] as $mediaKey) {
            if (is_array($body[$mediaKey] ?? null) && is_string($body[$mediaKey]['link'] ?? null)) {
                foreach (SecretRedactor::extractUrlSecrets($body[$mediaKey]['link']) as $urlSecret) {
                    $secrets[] = $urlSecret;
                }
            }
        }

        if (is_array($body['template'] ?? null) && is_array($body['template']['components'] ?? null)) {
            foreach ($body['template']['components'] as $component) {
                if (!is_array($component) || !is_array($component['parameters'] ?? null)) {
                    continue;
                }
                foreach ($component['parameters'] as $param) {
                    if (is_array($param) && is_string($param['text'] ?? null)) {
                        $trimmedParam = trim($param['text']);
                        if (strlen($trimmedParam) >= 4) {
                            $secrets[] = $trimmedParam;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($secrets));
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function extractMessageId(array $decoded): ?string
    {
        $data = $decoded['data'] ?? null;

        return is_array($data) ? WhatsAppMessageResponse::extractMessageIdFromData($data) : null;
    }

    private function recordTelemetry(
        AccountConfig $account,
        string $method,
        string $path,
        int $statusCode,
        float $durationMs,
        DateTimeImmutable $now,
        bool $successful,
        ?string $messageId,
        ?string $errorCode,
        ?string $errorMessage,
        ?RateLimitInfo $rateLimit,
    ): void {
        if ($this->recorder === null || !$this->recorder->isEnabled()) {
            return;
        }

        $this->recorder->record(new RecordedRequest(
            account: $account->name,
            sandbox: $account->sandbox,
            api: 'whatsapp',
            method: $method,
            endpoint: $path,
            statusCode: $statusCode,
            durationMs: round($durationMs, 2),
            occurredAt: $now,
            successful: $successful,
            jobId: $messageId,
            requestId: null,
            errorCode: $errorCode,
            errorMessage: $errorMessage,
            rateLimit: $rateLimit,
        ));
    }
}
