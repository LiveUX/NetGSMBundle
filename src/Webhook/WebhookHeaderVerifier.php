<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\WebhookAuthenticationException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies the custom authentication secret configured for Netgsm webhook callbacks
 * using constant-time `hash_equals()`.
 *
 * Supports two formats:
 * - `"Header-Name: secret-value"` — verifies an incoming HTTP header (recommended for SMS v3 & WhatsApp webhooks)
 * - `"query:param=secret-value"` — verifies a single incoming URL query parameter (ideal for URL-only callbacks such as Voice Message `<url>`)
 *
 * Operates fail-closed by default: missing/blank expected secrets are rejected with
 * {@see ConfigurationException} unless `$allowUnauthenticated` is explicitly enabled.
 */
final class WebhookHeaderVerifier
{
    private const string RFC_HEADER_NAME_PATTERN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/';
    private const string QUERY_PARAM_NAME_PATTERN = '/^[A-Za-z0-9._-]+\z/';

    /**
     * Validates an incoming webhook HTTP request against a configured `"Header-Name: expected-value"`
     * or `"query:param=expected-value"` line.
     *
     * @throws ConfigurationException         when the expected secret is missing (and unauthenticated mode is off) or malformed
     * @throws WebhookAuthenticationException when the incoming header/query token is missing, duplicated, or mismatched
     */
    public function verify(
        Request $request,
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

        if (strtolower($headerName) === 'query') {
            $this->verifyQueryParameter($request, $expectedValue);

            return;
        }

        if ($headerName === '' || $expectedValue === '' || preg_match(self::RFC_HEADER_NAME_PATTERN, $headerName) !== 1) {
            throw new ConfigurationException('Configured Netgsm webhook header must use a valid RFC 9110 header token name and non-empty value.');
        }

        $values = $request->headers->all($headerName);
        if (count($values) !== 1 || !is_string($values[0]) || !hash_equals($expectedValue, trim($values[0], " \t"))) {
            throw new WebhookAuthenticationException(sprintf('Incoming Netgsm webhook failed authentication for header "%s".', $headerName));
        }
    }

    private function verifyQueryParameter(Request $request, string $spec): void
    {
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
        if ($rawQuery !== null) {
            $actual = $this->extractSingleRawQueryParam($rawQuery, $paramName);
        } else {
            $actual = $this->extractFromParsedQueryBag($request, $paramName);
        }

        if ($actual === null || !hash_equals($expectedSecret, $actual)) {
            throw new WebhookAuthenticationException(sprintf('Incoming Netgsm webhook failed authentication for query parameter "%s".', $paramName));
        }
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

        $uriQuery = parse_url($requestUri, \PHP_URL_QUERY);

        return is_string($uriQuery) && $uriQuery !== '' ? $uriQuery : null;
    }

    private function extractFromParsedQueryBag(Request $request, string $paramName): ?string
    {
        $allQuery = $request->query->all();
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
        $targetMangled = $this->phpMangleParamName($paramName);
        $matches = [];

        foreach (explode('&', $rawQuery) as $pair) {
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
