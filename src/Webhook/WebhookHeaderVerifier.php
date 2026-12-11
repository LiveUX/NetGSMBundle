<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\WebhookAuthenticationException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies the custom authentication secret configured for Netgsm webhook callbacks
 * using constant-length HMAC comparison (`hash_hmac` + `hash_equals`) so neither content
 * nor secret length leaks via timing side-channels.
 *
 * Supports two formats:
 * - `"Header-Name: secret-value"` — verifies an incoming HTTP header (recommended for SMS v3, IYS & WhatsApp webhooks)
 * - `"query:param=secret-value"` — verifies a single incoming URL query parameter (ideal for URL-only callbacks such as Voice Message `<url>`)
 *
 * Operates fail-closed by default: missing/blank expected secrets are rejected with
 * {@see ConfigurationException} unless `$allowUnauthenticated` is explicitly enabled.
 */
final class WebhookHeaderVerifier
{
    public const string RFC_HEADER_NAME_PATTERN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/';

    /**
     * Ambient HTTP transport/routing headers that must never be used as a shared webhook secret header
     * (`Authorization` is intentionally permitted for `Authorization: Bearer <secret>` setups).
     *
     * @var array<string, true>
     */
    public const array FORBIDDEN_AUTH_HEADERS = [
        'accept' => true,
        'accept-charset' => true,
        'accept-encoding' => true,
        'accept-language' => true,
        'cache-control' => true,
        'connection' => true,
        'content-encoding' => true,
        'content-length' => true,
        'content-type' => true,
        'cookie' => true,
        'date' => true,
        'expect' => true,
        'forwarded' => true,
        'host' => true,
        'keep-alive' => true,
        'origin' => true,
        'pragma' => true,
        'range' => true,
        'referer' => true,
        'te' => true,
        'trailer' => true,
        'transfer-encoding' => true,
        'upgrade' => true,
        'user-agent' => true,
        'via' => true,
        'x-forwarded-for' => true,
        'x-forwarded-host' => true,
        'x-forwarded-port' => true,
        'x-forwarded-proto' => true,
        'x-real-ip' => true,
    ];

    private const string QUERY_PARAM_NAME_PATTERN = '/^[A-Za-z0-9._-]+\z/';
    private const int MAX_HEADER_VALUE_BYTES = 4096;
    private const int MAX_RAW_QUERY_BYTES = 4096;
    private const int MAX_QUERY_PAIRS = 64;
    private const int MAX_CACHED_DIGESTS = 16;

    private ?string $hmacKey = null;

    /** @var array<string, string> */
    private array $expectedDigestCache = [];

    /**
     * Validates an incoming webhook HTTP request against a configured `"Header-Name: expected-value"`
     * or `"query:param=expected-value"` line.
     *
     * @throws ConfigurationException         when the expected secret is missing (and unauthenticated mode is off) or malformed
     * @throws WebhookAuthenticationException when the incoming header/query token is missing, duplicated, oversized, or mismatched
     */
    public function verify(
        Request $request,
        #[SensitiveParameter]
        ?string $expectedHeaderLine,
        bool $allowUnauthenticated = false,
    ): void {
        if ($expectedHeaderLine === null || trim($expectedHeaderLine) === '') {
            if ($allowUnauthenticated) {
                return;
            }

            throw new ConfigurationException('Netgsm webhook authentication secret is not configured. Configure a secret header ("Header-Name: value" or "query:param=value") or explicitly set liveux_netgsm.webhooks.allow_unauthenticated to true.');
        }

        if (str_contains($expectedHeaderLine, "\r") || str_contains($expectedHeaderLine, "\n") || str_contains($expectedHeaderLine, "\0")) {
            throw new ConfigurationException('Configured Netgsm webhook header must be a single line without CR/LF or NUL characters.');
        }

        $colonPos = strpos($expectedHeaderLine, ':');
        if ($colonPos === false || $colonPos === 0) {
            throw new ConfigurationException('Configured Netgsm webhook header must use the "Header-Name: value" or "query:param=value" format.');
        }

        $headerName = trim(substr($expectedHeaderLine, 0, $colonPos));
        $expectedValue = trim(substr($expectedHeaderLine, $colonPos + 1));
        $lowerHeaderName = strtolower($headerName);

        if ($lowerHeaderName === 'query') {
            $this->verifyQueryParameter($request, $expectedValue);

            return;
        }

        if ($headerName === '' || $expectedValue === '' || preg_match(self::RFC_HEADER_NAME_PATTERN, $headerName) !== 1) {
            throw new ConfigurationException('Configured Netgsm webhook header must use a valid RFC 9110 header token name and non-empty value.');
        }

        if (isset(self::FORBIDDEN_AUTH_HEADERS[$lowerHeaderName])) {
            throw new ConfigurationException(sprintf('Ambient HTTP header "%s" cannot be used as a Netgsm webhook authentication secret header.', $headerName));
        }

        $values = $request->headers->all($headerName);
        if (count($values) !== 1 || !is_string($values[0]) || strlen($values[0]) > self::MAX_HEADER_VALUE_BYTES) {
            throw new WebhookAuthenticationException(sprintf('Incoming Netgsm webhook failed authentication for header "%s".', $headerName));
        }

        if (!$this->timingSafeEquals($expectedValue, trim($values[0], " \t"))) {
            throw new WebhookAuthenticationException(sprintf('Incoming Netgsm webhook failed authentication for header "%s".', $headerName));
        }
    }

    private function verifyQueryParameter(
        Request $request,
        #[SensitiveParameter]
        string $spec,
    ): void {
        $equalsPos = strpos($spec, '=');
        if ($equalsPos === false || $equalsPos === 0) {
            throw new ConfigurationException('Configured Netgsm webhook query secret must use the "query:param=value" format.');
        }

        $paramName = trim(substr($spec, 0, $equalsPos));
        $expectedSecret = trim(substr($spec, $equalsPos + 1));

        if ($paramName === '' || $expectedSecret === '' || preg_match(self::QUERY_PARAM_NAME_PATTERN, $paramName) !== 1) {
            throw new ConfigurationException('Configured Netgsm webhook query secret must use a valid parameter name and non-empty value.');
        }

        $rawQuery = $this->resolveRawQueryString($request);
        $actual = $rawQuery !== null
            ? $this->extractSingleRawQueryParam($rawQuery, $paramName)
            : $this->extractFromParsedQueryBag($request, $paramName);

        if ($actual === null || strlen($actual) > self::MAX_HEADER_VALUE_BYTES || !$this->timingSafeEquals($expectedSecret, $actual)) {
            throw new WebhookAuthenticationException(sprintf('Incoming Netgsm webhook failed authentication for query parameter "%s".', $paramName));
        }
    }

    /**
     * Constant-length HMAC comparison preventing secret length leakage without per-request CSPRNG syscalls.
     */
    private function timingSafeEquals(
        #[SensitiveParameter]
        string $expected,
        #[SensitiveParameter]
        string $actual,
    ): bool {
        $key = $this->hmacKey ??= random_bytes(32);

        $expectedDigest = $this->expectedDigestCache[$expected] ?? null;
        if ($expectedDigest === null) {
            $expectedDigest = hash_hmac('sha256', $expected, $key, true);
            if (count($this->expectedDigestCache) >= self::MAX_CACHED_DIGESTS) {
                unset($this->expectedDigestCache[array_key_first($this->expectedDigestCache)]);
            }
            $this->expectedDigestCache[$expected] = $expectedDigest;
        }

        return hash_equals(
            $expectedDigest,
            hash_hmac('sha256', $actual, $key, true),
        );
    }

    private function resolveRawQueryString(Request $request): ?string
    {
        $rawQuery = $request->server->get('QUERY_STRING');
        if (is_string($rawQuery) && $rawQuery !== '') {
            return $rawQuery;
        }

        $requestUri = $request->server->get('REQUEST_URI');
        if (!is_string($requestUri) || $requestUri === '') {
            return null;
        }

        // Direct '?' / '#' slicing avoids PHP parse_url() returning false on triple-slash URIs (e.g. "///path?token=a&token=b").
        $qPos = strpos($requestUri, '?');
        if ($qPos === false) {
            return null;
        }

        $slice = substr($requestUri, $qPos + 1);
        $hashPos = strpos($slice, '#');
        $uriQuery = $hashPos === false ? $slice : substr($slice, 0, $hashPos);

        return $uriQuery !== '' ? $uriQuery : null;
    }

    private function extractFromParsedQueryBag(Request $request, string $paramName): ?string
    {
        $allQuery = $request->query->all();
        if (count($allQuery) > self::MAX_QUERY_PAIRS) {
            throw new WebhookAuthenticationException(sprintf('Incoming Netgsm webhook query exceeded maximum parameter count (%d).', self::MAX_QUERY_PAIRS));
        }

        $targetMangled = $this->phpMangleParamName($paramName);

        foreach (array_keys($allQuery) as $rawKey) {
            $key = (string) $rawKey;
            if ($key === $paramName) {
                continue;
            }
            $baseName = str_contains($key, '[') ? substr($key, 0, (int) strpos($key, '[')) : $key;
            if ($this->phpMangleParamName($key) === $targetMangled || $this->phpMangleParamName($baseName) === $targetMangled) {
                throw new WebhookAuthenticationException(sprintf('Incoming Netgsm webhook failed authentication due to ambiguous query parameter "%s".', $paramName));
            }
        }

        $candidate = $allQuery[$paramName] ?? null;

        return is_string($candidate) ? $candidate : null;
    }

    private function extractSingleRawQueryParam(string $rawQuery, string $paramName): ?string
    {
        if (strlen($rawQuery) > self::MAX_RAW_QUERY_BYTES) {
            throw new WebhookAuthenticationException(sprintf('Incoming Netgsm webhook query string exceeded %d bytes.', self::MAX_RAW_QUERY_BYTES));
        }

        $pairs = preg_split('/[&;]/', $rawQuery, self::MAX_QUERY_PAIRS + 2);
        if (!is_array($pairs) || count($pairs) > self::MAX_QUERY_PAIRS) {
            throw new WebhookAuthenticationException(sprintf('Incoming Netgsm webhook query exceeded maximum parameter count (%d).', self::MAX_QUERY_PAIRS));
        }

        $targetMangled = $this->phpMangleParamName($paramName);
        $matches = [];

        foreach ($pairs as $pair) {
            if ($pair === '') {
                continue;
            }
            $eqPos = strpos($pair, '=');
            $rawName = $eqPos === false ? $pair : substr($pair, 0, $eqPos);
            $rawValue = $eqPos === false ? '' : substr($pair, $eqPos + 1);
            $decodedName = rawurldecode($rawName);

            if ($decodedName === $paramName) {
                $matches[] = rawurldecode($rawValue);
                continue;
            }

            // Use urldecode() for PHP parse_str collision detection (unencoded '+' -> space, '%2B' -> literal '+')
            // and truncate at the first NUL byte as PHP parse_str() does.
            $phpDecodedName = explode("\0", urldecode($rawName), 2)[0];
            $baseName = str_contains($phpDecodedName, '[') ? substr($phpDecodedName, 0, (int) strpos($phpDecodedName, '[')) : $phpDecodedName;
            if ($this->phpMangleParamName($phpDecodedName) === $targetMangled || $this->phpMangleParamName($baseName) === $targetMangled) {
                throw new WebhookAuthenticationException(sprintf('Incoming Netgsm webhook failed authentication due to ambiguous query parameter "%s".', $paramName));
            }
        }

        if (count($matches) !== 1) {
            return null;
        }

        return $matches[0];
    }

    private function phpMangleParamName(string $name): string
    {
        $truncated = explode("\0", $name, 2)[0];

        return str_replace(['.', ' ', '['], '_', ltrim($truncated, ' '));
    }
}
