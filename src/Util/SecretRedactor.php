<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

use BackedEnum;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use stdClass;
use Stringable;

/**
 * Scrubs credentials, Bearer tokens, API keys, and URL userinfo from exception messages,
 * error excerpts, and Web Profiler telemetry payloads.
 *
 * @internal
 */
final class SecretRedactor
{
    private const string QUERY_PATTERN = '/((?:^|[?&]|&amp;)(?:password|usercode|username|api_key|apikey|apiKey|token|access_token|accessToken|refresh_token|refreshToken|secret)=)[^&\s"\'<>]+/im';
    private const string XML_TAG_PATTERN = '/<(password|usercode|username|api_key|apikey|token|access_token|refresh_token)(\b[^>]*)>(?:<!\[CDATA\[(?:(?!\]\]>)[\s\S])*\]\]>|[^<]++)*<\/\1\s*>/i';
    private const string JSON_VALUE_PATTERN = '/("(?:password|api_key|apikey|apiKey|access_token|accessToken|refresh_token|refreshToken|token|secret|authorization)"\s*:\s*)"(?:\\\\.|[^"\\\\])*"/i';
    private const string URL_USERINFO_PATTERN = '/(https?:\/\/)(?:\[REDACTED\]|[^\/\s?#"\'<>)\],;])+@/i';
    private const string AUTH_HEADER_PATTERN = '/(Authorization\s*:\s*(?:Bearer|Basic)\s+)[^\s"\'<>]+/i';
    private const string ASCII_DELIM_HEX = '(?:[0-2][0-9A-Fa-f]|3[A-Fa-f]|40|5[B-Fb-f]|60|7[B-Fb-f])';

    /** @var list<string> */
    private const array SENSITIVE_KEYS = [
        'headers',
        'password',
        'api_key',
        'apikey',
        'access_token',
        'accesstoken',
        'refresh_token',
        'refreshtoken',
        'token',
        'secret',
        'authorization',
    ];

    /**
     * @param list<string> $extraSecrets
     */
    public static function scrubText(string $text, ?AccountConfig $account = null, array $extraSecrets = []): string
    {
        if ($text === '') {
            return '';
        }

        $redacted = $text;
        if ($account !== null || $extraSecrets !== []) {
            $redacted = self::scrubKnownSecrets($redacted, $account, $extraSecrets);
        }

        $redacted = (string) preg_replace(self::QUERY_PATTERN, '$1[REDACTED]', $redacted);
        $redacted = (string) preg_replace(self::XML_TAG_PATTERN, '<$1$2>[REDACTED]</$1>', $redacted);
        $redacted = (string) preg_replace(self::JSON_VALUE_PATTERN, '$1"[REDACTED]"', $redacted);
        $redacted = (string) preg_replace(self::URL_USERINFO_PATTERN, '$1[REDACTED]@', $redacted);

        return (string) preg_replace(self::AUTH_HEADER_PATTERN, '$1[REDACTED]', $redacted);
    }

    /**
     * Scrubs secrets and truncates an untrusted upstream response/error excerpt safely for exceptions.
     *
     * @param list<string> $extraSecrets
     */
    public static function scrubExcerpt(string $text, ?AccountConfig $account = null, int $maxLength = 250, array $extraSecrets = []): string
    {
        $scrubbed = self::scrubText(trim($text), $account, $extraSecrets);
        if (mb_strlen($scrubbed, 'UTF-8') <= $maxLength) {
            return $scrubbed;
        }

        return mb_substr($scrubbed, 0, $maxLength, 'UTF-8') . '…';
    }

    /**
     * Recursively redacts sensitive keys, scrubs secret patterns from string leaf values, and normalizes
     * arbitrary nested objects into profiler-serializable primitives.
     *
     * @param array<array-key, mixed> $data
     * @param list<string>            $extraSecrets
     *
     * @return array<array-key, mixed>
     */
    public static function redactObject(array $data, ?AccountConfig $account = null, array $extraSecrets = []): array
    {
        $sanitized = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $sanitized[$key] = '[REDACTED]';
                continue;
            }
            $sanitized[$key] = self::redactValue($value, $account, $extraSecrets);
        }

        return $sanitized;
    }

    /**
     * @param list<string> $extraSecrets
     */
    private static function redactValue(mixed $value, ?AccountConfig $account, array $extraSecrets): mixed
    {
        if (is_array($value)) {
            return self::redactObject($value, $account, $extraSecrets);
        }
        if ($value instanceof stdClass) {
            return (object) self::redactObject(get_object_vars($value), $account, $extraSecrets);
        }
        if (is_string($value)) {
            return self::scrubText($value, $account, $extraSecrets);
        }
        if ($value instanceof BackedEnum) {
            return is_string($value->value) ? self::scrubText($value->value, $account, $extraSecrets) : $value->value;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }
        if ($value instanceof Stringable) {
            return self::scrubText((string) $value, $account, $extraSecrets);
        }
        if (is_object($value)) {
            return sprintf('[object %s]', $value::class);
        }

        return $value;
    }

    /**
     * @param list<string> $extraSecrets
     */
    private static function scrubKnownSecrets(string $text, ?AccountConfig $account, array $extraSecrets): string
    {
        $candidates = $extraSecrets;
        if ($account !== null) {
            $candidates[] = $account->password;
            $candidates[] = $account->apiKey;
            $candidates[] = $account->iysApiKey;
            $candidates[] = $account->accessToken;
            if ($account->username !== null && $account->password !== null) {
                $candidates[] = base64_encode($account->username . ':' . $account->password);
            }
        }

        /** @var array<string, array{0: bool, 1: bool}> $needles variant => [checkLeft, checkRight] */
        $needles = [];
        foreach ($candidates as $secret) {
            if ($secret === null) {
                continue;
            }
            $charLength = self::secretCharLength($secret);
            if ($charLength < 4) {
                continue;
            }
            // Short secrets (4-7 chars, e.g. "1234") use word-boundary checks on alphanumeric edges so they
            // never mangle phone numbers, job IDs, or amounts in diagnostics (e.g. "905321234567").
            $isShort = $charLength < 8;
            $checkLeft = $isShort && self::startsWithWordChar($secret);
            $checkRight = $isShort && self::endsWithWordChar($secret);

            foreach (self::buildSecretVariants($secret) as $variant) {
                $prev = $needles[$variant] ?? [true, true];
                $needles[$variant] = [$prev[0] && $checkLeft, $prev[1] && $checkRight];
            }
        }

        uksort($needles, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($needles as $variant => [$checkLeft, $checkRight]) {
            $text = self::replaceSecretVariant($text, (string) $variant, $checkLeft, $checkRight);
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    private static function buildSecretVariants(string $secret): array
    {
        $htmlDefault = htmlspecialchars($secret, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $variants = [
            $secret,
            rawurlencode($secret),
            urlencode($secret),
            $htmlDefault,
            str_replace('&#039;', '&#39;', $htmlDefault),
            htmlspecialchars($secret, \ENT_QUOTES | \ENT_XML1 | \ENT_SUBSTITUTE, 'UTF-8'),
        ];

        if (mb_check_encoding($secret, 'UTF-8')) {
            $variants[] = htmlentities($secret, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        }

        foreach ([0, \JSON_UNESCAPED_SLASHES, \JSON_UNESCAPED_UNICODE, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES] as $flags) {
            $encoded = json_encode($secret, $flags);
            if (is_string($encoded) && strlen($encoded) >= 2) {
                $variants[] = substr($encoded, 1, -1);
            }
        }

        return array_values(array_unique(array_filter($variants, static fn (string $v): bool => $v !== '')));
    }

    private static function replaceSecretVariant(string $text, string $variant, bool $checkLeft, bool $checkRight): string
    {
        if (!str_contains($text, $variant)) {
            return $text;
        }

        if (!$checkLeft && !$checkRight) {
            return str_replace($variant, '[REDACTED]', $text);
        }

        $isUtf8 = mb_check_encoding($text, 'UTF-8') && mb_check_encoding($variant, 'UTF-8');
        $wordChars = $isUtf8 ? '\p{L}\p{N}' : 'A-Za-z0-9\x80-\xFF';
        $modifiers = $isUtf8 ? 'u' : '';

        $left = $checkLeft
            ? '(?:(?<![' . $wordChars . '])|(?<=%' . self::ASCII_DELIM_HEX . ')|(?<=(?<!\\\\)\\\\[nrtfb"\/])|(?<=(?<!\\\\)\\\\u00' . self::ASCII_DELIM_HEX . '))'
            : '';
        $right = $checkRight ? '(?![' . $wordChars . '])' : '';

        $replaced = preg_replace('/' . $left . preg_quote($variant, '/') . $right . '/' . $modifiers, '[REDACTED]', $text);

        return $replaced ?? $text;
    }

    private static function secretCharLength(string $secret): int
    {
        return mb_check_encoding($secret, 'UTF-8') ? mb_strlen($secret, 'UTF-8') : strlen($secret);
    }

    private static function startsWithWordChar(string $secret): bool
    {
        if (mb_check_encoding($secret, 'UTF-8')) {
            return preg_match('/^\A[\p{L}\p{N}]/u', $secret) === 1;
        }

        return preg_match('/^\A[A-Za-z0-9\x80-\xFF]/', $secret) === 1;
    }

    private static function endsWithWordChar(string $secret): bool
    {
        if (mb_check_encoding($secret, 'UTF-8')) {
            return preg_match('/[\p{L}\p{N}]\z/u', $secret) === 1;
        }

        return preg_match('/[A-Za-z0-9\x80-\xFF]\z/', $secret) === 1;
    }
}
