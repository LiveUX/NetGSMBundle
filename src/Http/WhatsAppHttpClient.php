<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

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
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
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
        ?array $body = null,
    ): array {
        $this->assertAllowedAndCredentials($account);
        $headers = ['Accept' => 'application/json'];
        $rawBody = null;

        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            try {
                $rawBody = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            } catch (JsonException $e) {
                throw new TransportException('Failed to encode Netgsm WhatsApp request body as JSON.', 0, $e);
            }
        }

        return $this->execute($account, strtoupper($method), $path, $headers, $rawBody);
    }

    public function requestMultipart(
        AccountConfig $account,
        string $path,
        array $fields,
        array $files,
    ): array {
        $this->assertAllowedAndCredentials($account);
        $multipart = MultipartBodyBuilder::build($fields, $files);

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
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function execute(
        AccountConfig $account,
        string $method,
        string $path,
        array $headers,
        ?string $rawBody,
    ): array {
        $url = rtrim($account->getEffectiveWhatsAppBaseUrl(), '/') . '/' . ltrim($path, '/');
        $options = [
            'auth_basic' => [(string) $account->username, (string) $account->password],
            'headers' => $headers,
            'timeout' => $account->timeout,
        ];
        if ($rawBody !== null) {
            $options['body'] = $rawBody;
        }

        $startedAt = microtime(true);
        $now = $this->now();

        try {
            $response = $this->httpClient->request($method, $url, $options);
            $statusCode = $response->getStatusCode();
            $responseHeaders = $response->getHeaders(false);
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            $durationMs = (microtime(true) - $startedAt) * 1000.0;
            $safeMessage = SecretRedactor::scrubText($e->getMessage(), $account);
            $safePrevious = $safeMessage === $e->getMessage() ? $e : null;
            $this->recordTelemetry($account, $method, $path, 0, $durationMs, $now, false, null, 'TRANSPORT_ERROR', $safeMessage, null);

            throw new TransportException(sprintf('Netgsm WhatsApp API transport error on %s %s: %s', $method, $path, $safeMessage), 0, $safePrevious);
        }

        $durationMs = (microtime(true) - $startedAt) * 1000.0;
        $rateLimit = RateLimitInfo::fromResponseHeaders($responseHeaders, $now);
        try {
            $decoded = $this->decodeJson($account, $content, $statusCode, $method, $path);
        } catch (TransportException $e) {
            $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $now, false, null, 'INVALID_JSON', $e->getMessage(), $rateLimit);

            throw $e;
        }
        $envelopeFailed = $this->isEnvelopeFailure($decoded);

        if ($statusCode < 200 || $statusCode >= 300 || $envelopeFailed) {
            $exception = $this->createException($account, $statusCode, $decoded, $rateLimit);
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
                'code' => $exception->rawErrorCode,
            ]);

            throw $exception;
        }

        $messageId = $this->extractMessageId($decoded);
        $this->recordTelemetry($account, $method, $path, $statusCode, $durationMs, $now, true, $messageId, null, null, $rateLimit);

        return $decoded;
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
     * @param array<string, mixed> $decoded
     */
    private function isEnvelopeFailure(array $decoded): bool
    {
        if (!array_key_exists('status', $decoded)) {
            return false;
        }

        $status = $decoded['status'];
        if (is_bool($status)) {
            return $status === false;
        }
        if (is_int($status)) {
            return $status === 0;
        }
        if (is_string($status)) {
            return in_array(strtolower(trim($status)), ['false', '0', 'error', 'failed'], true);
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(AccountConfig $account, string $content, int $statusCode, string $method, string $path): array
    {
        if ($statusCode === 204 || trim($content) === '') {
            return [];
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            if ($statusCode >= 400) {
                return ['status' => false, 'message' => mb_substr(SecretRedactor::scrubText(trim($content), $account), 0, 500, 'UTF-8')];
            }

            throw new TransportException(sprintf('Netgsm WhatsApp API returned invalid JSON (HTTP %d) on %s %s.', $statusCode, $method, $path), $statusCode, $e);
        }

        if (!is_array($decoded)) {
            if ($statusCode >= 400) {
                return ['status' => false, 'message' => mb_substr(SecretRedactor::scrubText(trim($content), $account), 0, 500, 'UTF-8')];
            }

            throw new TransportException(sprintf('Netgsm WhatsApp API returned unexpected JSON payload type (HTTP %d) on %s %s.', $statusCode, $method, $path), $statusCode);
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $decoded
     */
    private function createException(AccountConfig $account, int $statusCode, array $decoded, ?RateLimitInfo $rateLimit): ApiException|AuthenticationException
    {
        $errorBlock = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
        $nestedError = is_array($errorBlock['error'] ?? null) ? $errorBlock['error'] : $errorBlock;
        $rawCode = PayloadCaster::toNullableString($nestedError['code'] ?? ($decoded['code'] ?? null), trim: true);

        if (is_string($decoded['message'] ?? null) && trim($decoded['message']) !== '') {
            $rawMessage = trim($decoded['message']);
        } elseif (is_string($nestedError['message'] ?? null) && trim($nestedError['message']) !== '') {
            $rawMessage = trim($nestedError['message']);
        } elseif (is_string($decoded['error'] ?? null) && trim($decoded['error']) !== '') {
            $rawMessage = trim($decoded['error']);
        } else {
            $rawMessage = sprintf('Netgsm WhatsApp API error (HTTP %d).', $statusCode);
        }

        $message = SecretRedactor::scrubText($rawMessage, $account);

        $formatted = $rawCode !== null ? sprintf('[WA:%s] %s', $rawCode, $message) : $message;
        $retryAfter = $rateLimit?->retryAfterSeconds;

        if ($statusCode === 401) {
            return new AuthenticationException($formatted, $statusCode, null, $rawCode, null, null, null, $message, null, null, null, [], [], $retryAfter, $rateLimit);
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
     * @param array<string, mixed> $decoded
     */
    private function extractMessageId(array $decoded): ?string
    {
        $data = $decoded['data'] ?? null;
        if (!is_array($data)) {
            return null;
        }

        $directId = PayloadCaster::toNullableString($data['id'] ?? null, trim: true);
        if ($directId !== null) {
            return $directId;
        }

        $messages = $data['messages'] ?? null;
        if (is_array($messages) && is_array($messages[0] ?? null)) {
            $firstId = PayloadCaster::toNullableString($messages[0]['id'] ?? null, trim: true);
            if ($firstId !== null) {
                return $firstId;
            }
        }

        $nestedData = $data['data'] ?? null;
        if (is_array($nestedData) && is_array($nestedData['messages'] ?? null) && is_array($nestedData['messages'][0] ?? null)) {
            return PayloadCaster::toNullableString($nestedData['messages'][0]['id'] ?? null, trim: true);
        }

        return null;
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

    private function now(): DateTimeImmutable
    {
        return $this->clock !== null ? $this->clock->now() : new DateTimeImmutable();
    }
}
