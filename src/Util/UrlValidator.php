<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Shared RFC 3986 / WHATWG / SSRF-hardened URL validator for Netgsm API base URLs, webhook callback URLs,
 * and external media links.
 *
 * @internal
 */
final class UrlValidator
{
    private const string HOSTNAME_PATTERN = '/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\.?|\[[0-9A-Fa-f:.]+\])\z/';
    private const int MAX_DNS_HOSTNAME_LENGTH = 253;

    /** @var list<string> */
    private const array CLOUD_METADATA_HOSTS = [
        'metadata.google.internal',
        'metadata.goog',
        'instance-data',
        'instance-data.ec2.internal',
        'metadata',
        'metadata.azure.com',
        'metadata.azure.internal',
        '100.100.100.200',
        'fd00:ec2::254',
    ];

    /** @var list<string> */
    private const array CLOUD_METADATA_CIDRS = [
        '169.254.0.0/16',
        '100.100.100.200/32',
        'fe80::/10',
        'fd00:ec2::254/128',
        '::ffff:169.254.0.0/112',
        '::ffff:100.100.100.200/128',
    ];

    /** @var list<string> */
    private const array UNSPECIFIED_ZERO_CIDRS = [
        '0.0.0.0/8',
        '::/128',
        '::ffff:0.0.0.0/104',
    ];

    /** @var list<string> */
    private const array EXTRA_NON_PUBLIC_CIDRS = [
        '100.64.0.0/10',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.88.99.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/96',
        '::ffff:0:0/96',
        '::ffff:0:0:0/96',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/23',
        '2001:db8::/32',
        '2002::/16',
        '3fff::/20',
        'fc00::/7',
        'fe80::/10',
        'ff00::/8',
    ];

    /** @var list<string> */
    private const array NON_PUBLIC_TLD_SUFFIXES = [
        '.local',
        '.internal',
        '.home.arpa',
        '.svc',
        '.localdomain',
        '.lan',
        '.corp',
        '.home',
        '.intranet',
        '.private',
        '.invalid',
        '.alt',
    ];

    /**
     * Validates an optional Netgsm API base URL override (`auth_base_url`, `sms_base_url`, etc.).
     *
     * Enforces HTTPS on all external hosts (allowing cleartext `http://` only on local loopback
     * `localhost`/`127.0.0.1`/`[::1]` for test mock servers), blocks cloud IMDS, unspecified `0.0.0.0`/`[::]`,
     * and non-canonical IPv4 literals, and forbids backslashes, control characters, credentials, dot-segments,
     * queries, and fragments.
     */
    public static function assertBaseUrl(mixed $value, string $field): ?string
    {
        $normalized = PayloadCaster::toTrimmedStringOrNull($value, allowInt: true);
        if ($normalized === null) {
            return null;
        }

        if (preg_match('/[\s\x00-\x1F\x7F\\\\]/', $normalized) === 1) {
            throw new ConfigurationException(sprintf('Netgsm account "%s" must not contain whitespace, backslashes, or control characters.', $field));
        }

        $parts = self::parseStrictHttpUrl($normalized);
        if ($parts === null) {
            throw new ConfigurationException(sprintf('Netgsm account "%s" must be a valid http(s) base URL with a valid host.', $field));
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ConfigurationException(sprintf('Netgsm account "%s" must not embed credentials in the URL.', $field));
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new ConfigurationException(sprintf('Netgsm account "%s" must not contain query parameters or fragments.', $field));
        }

        if (isset($parts['path']) && self::hasDotSegments($parts['path'])) {
            throw new ConfigurationException(sprintf('Netgsm account "%s" must not contain "." or ".." path traversal segments.', $field));
        }

        $host = $parts['host'];
        if (self::isCloudMetadataHost($host) || self::isUnspecifiedHost($host)) {
            throw new ConfigurationException(sprintf('Netgsm account "%s" cannot target cloud metadata, unspecified, or link-local hosts.', $field));
        }

        if ($parts['scheme'] === 'http' && !self::isCanonicalLoopbackHost($host)) {
            throw new ConfigurationException(sprintf('Netgsm account "%s" must use "https://" for non-loopback hosts to protect API credentials in transit.', $field));
        }

        return rtrim($normalized, '/');
    }

    /**
     * Validates an outbound webhook callback or media URL sent to Netgsm servers.
     *
     * Blocks embedded credentials, backslashes, control characters, loopback/private/link-local/metadata/CGNAT/NAT64
     * hosts (including decimal/octal/hex/shorthand IPv4, IPv6 transition prefixes, and trailing-dot FQDNs),
     * and scrubs secrets on failure.
     */
    public static function assertPublicHttpUrl(
        #[SensitiveParameter]
        string $url,
        string $label,
        bool $forbidFragment = true,
    ): string {
        $trimmed = trim($url);
        if ($trimmed === '') {
            throw new ConfigurationException(sprintf('%s cannot be empty.', $label));
        }

        $safeDisplay = SecretRedactor::redactUrlQuery($trimmed);
        if (preg_match('/[\s\x00-\x1F\x7F\\\\]/', $trimmed) === 1) {
            throw new ConfigurationException(sprintf('%s "%s" must not contain whitespace, backslashes, or control characters.', $label, $safeDisplay));
        }

        $parts = self::parseStrictHttpUrl($trimmed);
        if ($parts === null || filter_var($trimmed, \FILTER_VALIDATE_URL) === false) {
            throw new ConfigurationException(sprintf('%s "%s" must be a valid http(s) URL.', $label, $safeDisplay));
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ConfigurationException(sprintf('%s "%s" must not embed credentials in the URL.', $label, $safeDisplay));
        }

        if ($forbidFragment && isset($parts['fragment'])) {
            throw new ConfigurationException(sprintf('%s "%s" must not contain a URL fragment (#).', $label, $safeDisplay));
        }

        if (self::isNonPublicHost($parts['host'])) {
            throw new ConfigurationException(sprintf('%s "%s" must target a publicly reachable host (loopback, private, and link-local addresses are not permitted).', $label, $safeDisplay));
        }

        return $trimmed;
    }

    /**
     * Validates DNS hostnames, bracketed IPv6 literals, and canonical dotted-quad IPv4 literals while
     * rejecting WHATWG non-canonical IPv4 forms (32-bit integers `2852039166`, octal `0177.0.0.1`, hex `0x7f000001`, shorthand `127.1`).
     */
    public static function isValidHostSyntax(string $host): bool
    {
        if ($host === '' || preg_match(self::HOSTNAME_PATTERN, $host) !== 1) {
            return false;
        }

        if (str_starts_with($host, '[')) {
            $ipv6 = substr($host, 1, -1);

            return filter_var($ipv6, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false;
        }

        $withoutTrailingDot = rtrim($host, '.');
        if ($withoutTrailingDot === '' || strlen($withoutTrailingDot) > self::MAX_DNS_HOSTNAME_LENGTH) {
            return false;
        }

        $lastDot = strrpos($withoutTrailingDot, '.');
        $finalLabel = $lastDot === false ? $withoutTrailingDot : substr($withoutTrailingDot, $lastDot + 1);

        // Per WHATWG URL §3.5 / RFC 1123, any host whose rightmost label is purely numeric or hex is parsed by
        // HTTP stacks (including libcurl) as an IPv4 address — require strict canonical 4-octet decimal IPv4.
        if (preg_match('/^(?:\d+|0x[0-9a-f]*)\z/i', $finalLabel) === 1) {
            return $withoutTrailingDot === $host
                && filter_var($host, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false
                && preg_match('/(?:^|\.)0\d/', $host) !== 1;
        }

        return true;
    }

    /**
     * @return array{scheme: string, host: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}|null
     */
    private static function parseStrictHttpUrl(string $url): ?array
    {
        // Reject empty port suffix (e.g. "https://example.com:" or "https://example.com:/v1") which parse_url silently drops.
        if (preg_match('/^https?:\/\/(?:\[[0-9A-Fa-f:.]+\]|[^\/:?#]+):(?:[\/?#]|\z)/i', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = $parts['host'];
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || !self::isValidHostSyntax($host)) {
            return null;
        }

        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            return null;
        }

        $parts['scheme'] = $scheme;

        return $parts;
    }

    private static function hasDotSegments(string $path): bool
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

    private static function normalizeHostForCheck(string $host): string
    {
        return rtrim(strtolower(trim($host, '[]')), '.');
    }

    /**
     * Canonical loopback check for allowing local `http://` test mock servers (`localhost`, `127.0.0.0/8`, `[::1]`).
     */
    private static function isCanonicalLoopbackHost(string $host): bool
    {
        $lower = self::normalizeHostForCheck($host);
        if ($lower === 'localhost' || str_ends_with($lower, '.localhost')) {
            return true;
        }

        if (filter_var($lower, \FILTER_VALIDATE_IP) !== false) {
            return IpUtils::checkIp($lower, ['127.0.0.0/8', '::1/128', '::ffff:127.0.0.0/104']);
        }

        return false;
    }

    private static function isLoopbackHost(string $host): bool
    {
        if (self::isCanonicalLoopbackHost($host)) {
            return true;
        }

        $embeddedIpv4 = self::extractEmbeddedIpv4(self::normalizeHostForCheck($host));

        return $embeddedIpv4 !== null && IpUtils::checkIp($embeddedIpv4, '127.0.0.0/8');
    }

    private static function isUnspecifiedHost(string $host): bool
    {
        $lower = self::normalizeHostForCheck($host);
        if (filter_var($lower, \FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (IpUtils::checkIp($lower, self::UNSPECIFIED_ZERO_CIDRS)) {
            return true;
        }

        $embeddedIpv4 = self::extractEmbeddedIpv4($lower);

        return $embeddedIpv4 !== null && IpUtils::checkIp($embeddedIpv4, '0.0.0.0/8');
    }

    private static function isCloudMetadataHost(string $host): bool
    {
        $lower = self::normalizeHostForCheck($host);
        if (in_array($lower, self::CLOUD_METADATA_HOSTS, true)) {
            return true;
        }

        if (filter_var($lower, \FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (IpUtils::checkIp($lower, self::CLOUD_METADATA_CIDRS)) {
            return true;
        }

        $embeddedIpv4 = self::extractEmbeddedIpv4($lower);

        return $embeddedIpv4 !== null && IpUtils::checkIp($embeddedIpv4, self::CLOUD_METADATA_CIDRS);
    }

    private static function isNonPublicHost(string $host): bool
    {
        if (self::isCloudMetadataHost($host) || self::isLoopbackHost($host) || self::isUnspecifiedHost($host)) {
            return true;
        }

        $lower = self::normalizeHostForCheck($host);
        foreach (self::NON_PUBLIC_TLD_SUFFIXES as $suffix) {
            if ($lower === ltrim($suffix, '.') || str_ends_with($lower, $suffix)) {
                return true;
            }
        }

        if (filter_var($lower, \FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (self::isNonPublicIpAddress($lower)) {
            return true;
        }

        $embeddedIpv4 = self::extractEmbeddedIpv4($lower);

        return $embeddedIpv4 !== null && self::isNonPublicIpAddress($embeddedIpv4);
    }

    private static function isNonPublicIpAddress(string $ip): bool
    {
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }

        return IpUtils::checkIp($ip, self::EXTRA_NON_PUBLIC_CIDRS);
    }

    /**
     * Extracts embedded IPv4 addresses from IPv6 transition prefixes (`::ffff:0:0/96`, `::ffff:0:0:0/96`,
     * `::/96` IPv4-compatible, `64:ff9b::/96` & `64:ff9b:1::/48` NAT64, and `2002::/16` 6to4) so hex-encoded
     * IPv6 literals like `[64:ff9b::a9fe:a9fe]` or `[::7f00:1]` cannot bypass IPv4 metadata/loopback/private rules.
     */
    private static function extractEmbeddedIpv4(string $ip): ?string
    {
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) === false) {
            return null;
        }

        $packed = @inet_pton($ip);
        if (!is_string($packed) || strlen($packed) !== 16) {
            return null;
        }

        $prefix12 = substr($packed, 0, 12);
        $tail4 = substr($packed, 12, 4);

        // ::ffff:0:0/96 (IPv4-mapped), ::ffff:0:0:0/96 (SIIT IPv4-translated), 64:ff9b::/96 (NAT64 WKP)
        if (
            $prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff"
            || $prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff\x00\x00"
            || $prefix12 === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00"
            || substr($packed, 0, 6) === "\x00\x64\xff\x9b\x00\x01"
        ) {
            $ntop = @inet_ntop($tail4);

            return is_string($ntop) ? $ntop : null;
        }

        // ::/96 deprecated IPv4-compatible IPv6 (excluding ::0 and ::1 which are pure IPv6 unspecified/loopback)
        if ($prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00" && $tail4 !== "\x00\x00\x00\x00" && $tail4 !== "\x00\x00\x00\x01") {
            $ntop = @inet_ntop($tail4);

            return is_string($ntop) ? $ntop : null;
        }

        // 2002::/16 (6to4 embeds IPv4 in bits 16..47 = bytes 2..5)
        if (substr($packed, 0, 2) === "\x20\x02") {
            $ntop = @inet_ntop(substr($packed, 2, 4));

            return is_string($ntop) ? $ntop : null;
        }

        return null;
    }
}
