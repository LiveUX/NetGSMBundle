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
use LiveUX\NetgsmBundle\Exception\ForbiddenException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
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

    public function postXml(
        AccountConfig $account,
        string $api,
        string $path,
        #[SensitiveParameter]
        string $xml,
    ): string {
        HttpTransportHelper::assertSafePath($path, $api);
        $this->assertAllowedAndCredentials($account, $api);

        $extraSecrets = [];
        if (stripos($xml, '<url') !== false && preg_match_all('/<url\b[^>]*>([^<]+)<\/url\s*>/i', $xml, $matches) > 0) {
            foreach ($matches[1] as $rawUrl) {
                $decodedUrl = html_entity_decode($rawUrl, \ENT_QUOTES | \ENT_XML1, 'UTF-8');
                foreach (SecretRedactor::extractUrlSecrets($decodedUrl) as $urlSecret) {
                    $extraSecrets[] = $urlSecret;
                }
            }
        }

        return $this->send(
            account: $account,
            api: $api,
            path: $path,
            query: [],
            headers: ['Content-Type' => 'application/xml; charset=utf-8'],
            body: $xml,
            extraSecrets: $extraSecrets,
        );
    }

    public function postJson(
        AccountConfig $account,
        string $api,
        string $path,
        #[SensitiveParameter]
        array $payload,
    ): string {
        HttpTransportHelper::assertSafePath($path, $api);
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

    public function postQuery(
        AccountConfig $account,
        string $api,
        string $path,
        #[SensitiveParameter]
        array $query,
    ): string {
        HttpTransportHelper::assertSafePath($path, $api);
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

    public function postMultipart(
        AccountConfig $account,
        string $api,
        string $path,
        #[SensitiveParameter]
        array $fields,
        array $files = [],
    ): string {
        HttpTransportHelper::assertSafePath($path, $api);
        $this->assertAllowedAndCredentials($account, $api);
        $multipart = MultipartBodyBuilder::buildStreamable($fields, $files);

        try {
            return $this->send(
                account: $account,
                api: $api,
                path: $path,
                query: [],
                headers: ['Content-Type' => $multipart['contentType']],
                body: $multipart['body'],
            );
        } finally {
            ($multipart['close'])();
        }
    }

    /**
     * @param array<string, string|int>       $query
     * @param array<string, string>           $headers
     * @param string|Closure(int):string|null $body
     * @param list<string>                    $extraSecrets
     */
    private function send(
        AccountConfig $account,
        string $api,
        string $path,
        #[SensitiveParameter]
        array $query,
        array $headers,
        #[SensitiveParameter]
        string|Closure|null $body,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): string {
        $url = rtrim($account->getEffectiveLegacyBaseUrl(), '/') . '/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', \PHP_QUERY_RFC3986);
        }

        $options = [
            'headers' => $headers,
            'buffer' => false,
            'max_redirects' => 0,
            'timeout' => $account->timeout,
            'max_duration' => HttpTransportHelper::defaultMaxDuration($account->timeout),
        ];
        if ($body !== null) {
            $options['body'] = $body;
        }

        $telemetryEnabled = HttpTransportHelper::isTelemetryEnabled($this->recorder);
        $startedAt = $telemetryEnabled ? microtime(true) : 0.0;
        $now = $telemetryEnabled ? HttpTransportHelper::now($this->clock) : null;

        try {
            $response = $this->httpClient->request('POST', $url, $options);
            $statusCode = $response->getStatusCode();
            $responseHeaders = ($telemetryEnabled || $statusCode < 200 || $statusCode >= 300)
                ? $response->getHeaders(false)
                : [];
            $content = HttpTransportHelper::readBoundedResponse(
                $this->httpClient,
                $response,
                $account->timeout,
                HttpTransportHelper::MAX_API_RESPONSE_BYTES,
                $api,
                'POST',
                $path,
            );
        } catch (TransportExceptionInterface $e) {
            $safeMessage = SecretRedactor::scrubText($e->getMessage(), $account, $extraSecrets);
            if ($telemetryEnabled) {
                $durationMs = (microtime(true) - $startedAt) * 1000.0;
                $this->recordTelemetry($account, $api, $path, 0, $durationMs, $now ?? HttpTransportHelper::now($this->clock), false, 'TRANSPORT_ERROR', $safeMessage, null);
            }
            // Omit raw $previous when any secret was scrubbed or sensitive query parameters were sent.
            $safePrevious = ($query === [] && $safeMessage === $e->getMessage()) ? $e : null;

            throw new TransportException(sprintf('Netgsm %s API transport error on POST %s: %s', $api, $path, $safeMessage), 0, $safePrevious);
        }

        $successful = $statusCode >= 200 && $statusCode < 300;
        if ($successful && !$telemetryEnabled) {
            return $content;
        }

        $now ??= HttpTransportHelper::now($this->clock);
        $durationMs = $telemetryEnabled ? (microtime(true) - $startedAt) * 1000.0 : 0.0;
        $rateLimit = RateLimitInfo::fromResponseHeaders($responseHeaders, $now);

        if (!$successful) {
            $excerpt = SecretRedactor::scrubExcerpt($content, $account, 250, $extraSecrets);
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
}
