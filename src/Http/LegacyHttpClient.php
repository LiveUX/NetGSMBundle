<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use DateTimeImmutable;
use JsonException;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\ForbiddenException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Shared transport for Netgsm's Voice Message, Fax, and Landline services on `api.netgsm.com.tr`.
 */
final readonly class LegacyHttpClient implements LegacyHttpClientInterface
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private ?RequestRecorderInterface $recorder = null,
        private ?LoggerInterface $logger = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function postXml(AccountConfig $account, string $api, string $path, string $xml): string
    {
        $this->assertAllowedAndCredentials($account, $api);

        return $this->send(
            account: $account,
            api: $api,
            path: $path,
            query: [],
            headers: ['Content-Type' => 'application/xml; charset=utf-8'],
            body: $xml,
        );
    }

    public function postJson(AccountConfig $account, string $api, string $path, array $payload): string
    {
        $this->assertAllowedAndCredentials($account, $api);

        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            throw new TransportException(sprintf('Failed to encode Netgsm %s JSON payload.', $api), 0, $e);
        }

        return $this->send(
            account: $account,
            api: $api,
            path: $path,
            query: [],
            headers: ['Content-Type' => 'application/json'],
            body: $json,
        );
    }

    public function postQuery(AccountConfig $account, string $api, string $path, array $query): string
    {
        $this->assertAllowedAndCredentials($account, $api);

        return $this->send(
            account: $account,
            api: $api,
            path: $path,
            query: $query,
            headers: [],
            body: null,
        );
    }

    public function postMultipart(AccountConfig $account, string $api, string $path, array $fields, array $files = []): string
    {
        $this->assertAllowedAndCredentials($account, $api);
        $multipart = MultipartBodyBuilder::build($fields, $files);

        return $this->send(
            account: $account,
            api: $api,
            path: $path,
            query: [],
            headers: ['Content-Type' => $multipart['contentType']],
            body: $multipart['body'],
        );
    }

    /**
     * @param array<string, string|int> $query
     * @param array<string, string>     $headers
     */
    private function send(
        AccountConfig $account,
        string $api,
        string $path,
        array $query,
        array $headers,
        ?string $body,
    ): string {
        $url = rtrim($account->getEffectiveLegacyBaseUrl(), '/') . '/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', \PHP_QUERY_RFC3986);
        }

        $options = [
            'headers' => $headers,
            'timeout' => $account->timeout,
        ];
        if ($body !== null) {
            $options['body'] = $body;
        }

        $startedAt = microtime(true);
        $now = $this->now();

        try {
            $response = $this->httpClient->request('POST', $url, $options);
            $statusCode = $response->getStatusCode();
            $responseHeaders = $response->getHeaders(false);
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            $durationMs = (microtime(true) - $startedAt) * 1000.0;
            $safeMessage = SecretRedactor::scrubText($e->getMessage(), $account);
            $this->recordTelemetry($account, $api, $path, 0, $durationMs, $now, false, 'TRANSPORT_ERROR', $safeMessage, null);
            // Omit raw $previous when any secret was scrubbed or sensitive query parameters were sent.
            $safePrevious = ($query === [] && $safeMessage === $e->getMessage()) ? $e : null;

            throw new TransportException(sprintf('Netgsm %s API transport error on POST %s: %s', $api, $path, $safeMessage), 0, $safePrevious);
        }

        $durationMs = (microtime(true) - $startedAt) * 1000.0;
        $rateLimit = RateLimitInfo::fromResponseHeaders($responseHeaders, $now);
        $successful = $statusCode >= 200 && $statusCode < 300;

        if (!$successful) {
            $excerpt = $this->truncateExcerpt(SecretRedactor::scrubText(trim($content), $account));
            $this->recordTelemetry($account, $api, $path, $statusCode, $durationMs, $now, false, (string) $statusCode, $excerpt, $rateLimit);
            $this->logger?->warning('Netgsm legacy API returned non-2xx HTTP status.', [
                'account' => $account->name,
                'api' => $api,
                'path' => $path,
                'status' => $statusCode,
            ]);

            throw $this->createHttpException($api, $path, $statusCode, $excerpt, $rateLimit);
        }

        $this->recordTelemetry($account, $api, $path, $statusCode, $durationMs, $now, true, null, null, $rateLimit);

        return $content;
    }

    private function assertAllowedAndCredentials(AccountConfig $account, string $api): void
    {
        if ($account->sandbox && $account->legacyBaseUrl === null) {
            throw new ConfigurationException(sprintf('Netgsm %s API does not have a Sandbox environment. Account "%s" has sandbox=true; use a live account or configure "legacy_base_url" explicitly.', $api, $account->name));
        }

        if (!$account->hasCredentials()) {
            throw new ConfigurationException(sprintf('Netgsm %s API requires "username" and "password" configured on account "%s".', $api, $account->name));
        }
    }

    private function createHttpException(
        string $api,
        string $path,
        int $statusCode,
        string $excerpt,
        ?RateLimitInfo $rateLimit,
    ): ApiException|AuthenticationException {
        $message = sprintf(
            'Netgsm %s API HTTP %d error on POST %s%s',
            $api,
            $statusCode,
            $path,
            $excerpt !== '' ? ': ' . $excerpt : '.',
        );

        if ($statusCode === 401) {
            return new AuthenticationException($message, 401, null, '401', null, null, null, $excerpt !== '' ? $excerpt : $message, null, null, null, [], [], $rateLimit?->retryAfterSeconds, $rateLimit);
        }

        if ($statusCode === 403) {
            return new ForbiddenException($message, 403, null, '403', $excerpt !== '' ? $excerpt : $message, null, null, [], [], false, $rateLimit?->retryAfterSeconds, $rateLimit);
        }

        if ($statusCode === 429) {
            return new RateLimitException($message, 429, null, '429', $excerpt !== '' ? $excerpt : $message, null, null, [], [], false, $rateLimit?->retryAfterSeconds, $rateLimit);
        }

        return new ApiException($message, $statusCode, null, (string) $statusCode, $excerpt !== '' ? $excerpt : $message, null, null, [], [], false, $rateLimit?->retryAfterSeconds, $rateLimit);
    }

    private function truncateExcerpt(string $text): string
    {
        if (mb_strlen($text, 'UTF-8') <= 250) {
            return $text;
        }

        return mb_substr($text, 0, 250, 'UTF-8') . '…';
    }

    private function recordTelemetry(
        AccountConfig $account,
        string $api,
        string $path,
        int $statusCode,
        float $durationMs,
        DateTimeImmutable $now,
        bool $successful,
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
            api: $api,
            method: 'POST',
            endpoint: $path,
            statusCode: $statusCode,
            durationMs: round($durationMs, 2),
            occurredAt: $now,
            successful: $successful,
            jobId: null,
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
