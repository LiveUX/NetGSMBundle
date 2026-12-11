<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use DateTimeImmutable;
use JsonException;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Shared transport utilities for Netgsm HTTP clients (header extraction, bounded streaming, JSON decoding, path safety, clock & telemetry guards).
 *
 * @internal
 */
final class HttpTransportHelper
{
    public const int DEFAULT_JSON_DEPTH = 64;
    public const int MAX_AUTH_RESPONSE_BYTES = 1_048_576; // 1 MB upper bound for OAuth token responses
    public const int MAX_API_RESPONSE_BYTES = 16_777_216; // 16 MB upper bound for REST/XML API responses

    private const string SAFE_ASCII_PATH_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789/_-.:@';

    public static function now(?ClockInterface $clock): DateTimeImmutable
    {
        return $clock !== null ? $clock->now() : new DateTimeImmutable();
    }

    public static function isTelemetryEnabled(?RequestRecorderInterface $recorder): bool
    {
        return $recorder !== null && $recorder->isEnabled();
    }

    /**
     * Hard wall-clock transfer duration cap preventing Slowloris responses from stalling workers indefinitely.
     */
    public static function defaultMaxDuration(float $timeout): float
    {
        return max($timeout * 2.0, $timeout + 5.0);
    }

    /**
     * @param array<array<string>> $headers
     */
    public static function extractHeader(array $headers, string $name): ?string
    {
        $values = $headers[$name] ?? null;
        if (!is_array($values) || !isset($values[0])) {
            return null;
        }

        $trimmed = trim($values[0]);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Rejects path traversal segments (`.`, `..`, `%2e`), encoded slashes/backslashes/CTLs, query/fragment delimiters,
     * backslashes, and control characters in API subpaths.
     */
    public static function assertSafePath(string $path, string $apiLabel): string
    {
        if (
            $path !== ''
            && !str_contains($path, '/.')
            && !str_starts_with($path, '.')
            && strspn($path, self::SAFE_ASCII_PATH_CHARS) === strlen($path)
        ) {
            return ltrim($path, '/');
        }

        if (
            $path === ''
            || preg_match('/[\s\x00-\x1F\x7F?#\\\\]/', $path) === 1
            || preg_match('/%2[eEfF]|%5[cC]|%[01][0-9A-Fa-f]|%7[fF]/', $path) === 1
            || self::containsDotSegment($path)
        ) {
            throw new ConfigurationException(sprintf('Invalid Netgsm %s API request path "%s".', $apiLabel, SecretRedactor::sanitizeLogScalar($path) ?? ''));
        }

        return ltrim($path, '/');
    }

    /**
     * Streams and bounds an HTTP response body up to `$maxBytes` (checking both `Content-Length` and decompressed chunk bytes)
     * so an oversized or gzip-bomb upstream response cancels immediately instead of exhausting worker memory.
     */
    public static function readBoundedResponse(
        HttpClientInterface $httpClient,
        ResponseInterface $response,
        float $timeout,
        int $maxBytes,
        string $apiLabel,
        string $method,
        string $path,
    ): string {
        $headers = $response->getHeaders(false);
        $contentLength = self::extractHeader($headers, 'content-length');
        if ($contentLength !== null && ctype_digit($contentLength)) {
            $stripped = ltrim($contentLength, '0');
            if (strlen($stripped) > 10 || ($stripped !== '' && (int) $stripped > $maxBytes)) {
                $response->cancel();

                throw new TransportException(sprintf('Netgsm %s API response exceeded %d-byte limit on %s %s.', $apiLabel, $maxBytes, $method, $path));
            }
        }

        $chunks = [];
        $totalBytes = 0;

        foreach ($httpClient->stream($response, $timeout) as $chunk) {
            if ($chunk->isLast()) {
                break;
            }

            $piece = $chunk->getContent();
            if ($piece === '') {
                continue;
            }

            $totalBytes += strlen($piece);
            if ($totalBytes > $maxBytes) {
                $response->cancel();

                throw new TransportException(sprintf('Netgsm %s API response exceeded %d-byte limit on %s %s.', $apiLabel, $maxBytes, $method, $path));
            }

            $chunks[] = $piece;
        }

        return $chunks === [] ? '' : implode('', $chunks);
    }

    /**
     * Decodes a JSON response body with bounded depth (64), falling back to a secret-scrubbed excerpt map on HTTP >= 400.
     *
     * @param list<string> $extraSecrets
     * @param int<1, max>  $maxDepth
     *
     * @return array<array-key, mixed>
     */
    public static function decodeJsonBody(
        #[SensitiveParameter]
        string $rawBody,
        int $statusCode,
        string $method,
        string $path,
        string $apiLabel,
        string $errorFallbackField,
        AccountConfig $account,
        #[SensitiveParameter]
        array $extraSecrets = [],
        bool $allowEmpty2xx = false,
        int $maxDepth = self::DEFAULT_JSON_DEPTH,
    ): array {
        if (trim($rawBody) === '') {
            if ($allowEmpty2xx || $statusCode === 204 || $statusCode >= 400) {
                return [];
            }

            throw new TransportException(sprintf('Netgsm %s API returned empty response body (HTTP %d) on %s %s.', $apiLabel, $statusCode, $method, $path), $statusCode);
        }

        try {
            $decoded = json_decode($rawBody, true, $maxDepth, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            if ($statusCode >= 400) {
                return [$errorFallbackField => SecretRedactor::scrubExcerpt($rawBody, $account, 500, $extraSecrets)];
            }

            throw new TransportException(sprintf('Netgsm %s API returned invalid JSON (HTTP %d) on %s %s.', $apiLabel, $statusCode, $method, $path), $statusCode, $e);
        }

        if (!is_array($decoded)) {
            if ($statusCode >= 400) {
                return [$errorFallbackField => SecretRedactor::scrubExcerpt($rawBody, $account, 500, $extraSecrets)];
            }

            throw new TransportException(sprintf('Netgsm %s API returned unexpected JSON payload type (HTTP %d) on %s %s.', $apiLabel, $statusCode, $method, $path), $statusCode);
        }

        return $decoded;
    }

    private static function containsDotSegment(string $path): bool
    {
        foreach ([$path, rawurldecode($path)] as $candidate) {
            foreach (explode('/', str_replace('\\', '/', $candidate)) as $segment) {
                if ($segment === '.' || $segment === '..') {
                    return true;
                }
            }
        }

        return false;
    }
}
