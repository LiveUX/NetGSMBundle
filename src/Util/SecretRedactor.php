<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

use BackedEnum;
use Closure;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use SensitiveParameter;
use stdClass;
use Stringable;
use WeakMap;

/**
 * Scrubs credentials, Bearer tokens, API keys, and URL userinfo from exception messages,
 * error excerpts, logger contexts, and Web Profiler telemetry payloads.
 *
 * @internal
 */
final class SecretRedactor
{
    private const string QUERY_PATTERN = '/((?:^|[?&;]|&amp;)(?:password|usercode|username|api_key|apikey|apiKey|iys_api_key|iysApiKey|token|access_token|accessToken|refresh_token|refreshToken|secret|webhook_secret|webhookSecret|pin)=)[^&\s;"\'<>]++/im';
    private const string XML_TAG_PATTERN = '/<(password|usercode|username|api_key|apikey|iys_api_key|token|access_token|refresh_token|secret|pin)(\b[^>]*)>(?:<!\[CDATA\[(?:(?!\]\]>)[\s\S])*+\]\]>|[^<]++)*+<\/\1\s*>/i';
    private const string XML_URL_TAG_PATTERN = '/<(url)(\b[^>]*)>([^<]++)<\/\1\s*>/i';
    private const string JSON_VALUE_PATTERN = '/("(?:headers|password|usercode|api_key|apikey|apiKey|iys_api_key|iysApiKey|x-api-key|x_api_key|access_token|accessToken|refresh_token|refreshToken|token|secret|webhook_secret|webhookSecret|pin|authorization|proxy-authorization)"\s*:\s*)(?:"(?:[^"\\\\]++|\\\\.)*+"|-?\d++)/i';
    private const string ESCAPED_JSON_VALUE_PATTERN = '/(\\\\"(?:headers|password|usercode|api_key|apikey|apiKey|iys_api_key|iysApiKey|x-api-key|x_api_key|access_token|accessToken|refresh_token|refreshToken|token|secret|webhook_secret|webhookSecret|pin|authorization|proxy-authorization)\\\\"\s*:\s*)(?:\\\\"(?:[^"\\\\]++|\\\\[^"])*+\\\\"|-?\d++)/i';
    private const string URL_USERINFO_PATTERN = '/(https?:\/\/)(?:[^\/\s?#@"\'<>)\],;]++@)++/i';
    private const string AUTH_HEADER_PATTERN = '/((?:Proxy-)?Authorization\s*:\s*(?:Bearer|Basic|Token|ApiKey)\s+|(?:X-Api-Key|Api-Key|ApiKey)\s*:\s*)[^\s"\'<>]++/i';
    private const string JWT_TOKEN_PATTERN = '/(\bBearer\s+|\b)eyJ[A-Za-z0-9_-]{8,}\.eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/';
    private const string ASCII_DELIM_HEX = '(?:[0-2][0-9A-Fa-f]|3[A-Fa-f]|40|5[B-Fb-f]|60|7[B-Fb-f])';
    private const string UNRESERVED_ASCII = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_.~';
    private const int MAX_REDACT_DEPTH = 16;

    /** @var array<string, true> */
    private const array SENSITIVE_KEY_MAP = [
        'headers' => true,
        'password' => true,
        'usercode' => true,
        'api_key' => true,
        'apikey' => true,
        'iys_api_key' => true,
        'iysapikey' => true,
        'x-api-key' => true,
        'x_api_key' => true,
        'access_token' => true,
        'accesstoken' => true,
        'refresh_token' => true,
        'refreshtoken' => true,
        'token' => true,
        'secret' => true,
        'webhook_secret' => true,
        'webhooksecret' => true,
        'pin' => true,
        'authorization' => true,
        'proxy-authorization' => true,
    ];

    /** @var WeakMap<AccountConfig, array<int|string, array{0: bool, 1: bool}>>|null */
    private static ?WeakMap $accountNeedlesCache = null;

    /**
     * @param list<string> $extraSecrets
     */
    public static function scrubText(
        #[SensitiveParameter]
        string $text,
        ?AccountConfig $account = null,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): string {
        if ($text === '') {
            return '';
        }

        $needles = ($account !== null || $extraSecrets !== [])
            ? self::compileNeedles($account, $extraSecrets)
            : [];

        return self::scrubWithNeedles($text, $needles);
    }

    /**
     * Compiles account and extra secret needles once for batch scrubbing loops (e.g. violation arrays).
     *
     * @param list<string> $extraSecrets
     *
     * @return Closure(string): string
     */
    public static function createScrubber(
        ?AccountConfig $account = null,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): Closure {
        $needles = ($account !== null || $extraSecrets !== [])
            ? self::compileNeedles($account, $extraSecrets)
            : [];

        return static fn (string $text): string => $text === '' ? '' : self::scrubWithNeedles($text, $needles);
    }

    /**
     * Scrubs secrets and truncates an untrusted upstream response/error excerpt safely for exceptions.
     *
     * Pre-slices oversized upstream payloads on a safe UTF-8 byte boundary before PCRE evaluation
     * to prevent regex CPU spikes on multi-megabyte error responses.
     *
     * @param list<string> $extraSecrets
     */
    public static function scrubExcerpt(
        #[SensitiveParameter]
        string $text,
        ?AccountConfig $account = null,
        int $maxLength = 250,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): string {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return '';
        }

        $byteCap = max($maxLength * 4 + 4096, 8192);
        $bounded = strlen($trimmed) > $byteCap ? mb_strcut($trimmed, 0, $byteCap, 'UTF-8') : $trimmed;
        $scrubbed = self::scrubText($bounded, $account, $extraSecrets);

        if (mb_strlen($scrubbed, 'UTF-8') <= $maxLength) {
            return $scrubbed;
        }

        return mb_substr($scrubbed, 0, $maxLength, 'UTF-8') . '…';
    }

    /**
     * Masks all query parameter values (`?key=[REDACTED]`), strips `#fragment`, and masks URL userinfo.
     */
    public static function redactUrlQuery(#[SensitiveParameter] string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }

        $clean = mb_scrub($trimmed, 'UTF-8');
        if (str_contains($clean, '@')) {
            $clean = self::safePregReplace(self::URL_USERINFO_PATTERN, '$1[REDACTED]@', $clean);
        }

        $fragmentPos = strpos($clean, '#');
        if ($fragmentPos !== false) {
            $clean = substr($clean, 0, $fragmentPos);
        }

        $qPos = strpos($clean, '?');
        if ($qPos === false) {
            return $clean;
        }

        $prefix = substr($clean, 0, $qPos + 1);
        $queryPart = substr($clean, $qPos + 1);

        $parts = preg_split('/([&;])/', $queryPart, -1, \PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return $prefix . '[REDACTED]';
        }

        $redacted = '';
        foreach ($parts as $index => $part) {
            if (($index % 2) === 1) {
                $redacted .= $part;
                continue;
            }
            if ($part === '') {
                continue;
            }
            $eqPos = strpos($part, '=');
            $paramName = $eqPos === false ? $part : substr($part, 0, $eqPos);
            $redacted .= $paramName . '=[REDACTED]';
        }

        return $prefix . $redacted;
    }

    /**
     * Extracts query parameter values and userinfo credentials (4+ chars) from a callback/webhook URL
     * so outbound HTTP transports can scrub echoed custom query secrets (e.g. `?auth_key=...`) from error responses.
     *
     * @return list<string>
     */
    public static function extractUrlSecrets(#[SensitiveParameter] string $url): array
    {
        $trimmed = trim($url);
        if ($trimmed === '' || (!str_contains($trimmed, '?') && !str_contains($trimmed, '@'))) {
            return [];
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return [];
        }

        $secrets = [];
        foreach (['user', 'pass'] as $field) {
            if (isset($parts[$field]) && $parts[$field] !== '') {
                $secrets[] = $parts[$field];
                $secrets[] = rawurldecode($parts[$field]);
            }
        }

        if (isset($parts['query']) && $parts['query'] !== '') {
            foreach (preg_split('/[&;]/', $parts['query']) ?: [] as $pair) {
                $eqPos = strpos($pair, '=');
                if ($eqPos === false) {
                    continue;
                }
                $rawVal = substr($pair, $eqPos + 1);
                if ($rawVal !== '') {
                    $secrets[] = $rawVal;
                    $secrets[] = rawurldecode($rawVal);
                }
            }
        }

        return array_values(array_unique(array_filter(
            $secrets,
            static fn (string $v): bool => self::secretCharLength($v) >= 4,
        )));
    }

    /**
     * Scrubs secrets and strips CR/LF/NUL/ANSI control bytes from untrusted values before PSR-3 logging.
     *
     * @param list<string> $extraSecrets
     */
    public static function sanitizeLogScalar(
        #[SensitiveParameter]
        ?string $value,
        ?AccountConfig $account = null,
        int $maxLength = 200,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): ?string {
        if ($value === null) {
            return null;
        }

        $byteCap = max($maxLength * 4 + 4096, 8192);
        $bounded = strlen($value) > $byteCap ? mb_strcut($value, 0, $byteCap, 'UTF-8') : $value;
        $scrubbed = self::scrubText($bounded, $account, $extraSecrets);
        $singleLine = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $scrubbed));
        if ($singleLine === '') {
            return null;
        }

        if (mb_strlen($singleLine, 'UTF-8') <= $maxLength) {
            return $singleLine;
        }

        return mb_substr($singleLine, 0, $maxLength, 'UTF-8') . '…';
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
    public static function redactObject(
        #[SensitiveParameter]
        array $data,
        ?AccountConfig $account = null,
        #[SensitiveParameter]
        array $extraSecrets = [],
    ): array {
        if ($data === []) {
            return [];
        }

        $needles = ($account !== null || $extraSecrets !== [])
            ? self::compileNeedles($account, $extraSecrets)
            : [];

        $seenObjects = [];

        return self::redactObjectWithNeedles($data, $needles, 0, $seenObjects);
    }

    /**
     * @param array<array-key, mixed>                    $data
     * @param array<int|string, array{0: bool, 1: bool}> $needles
     * @param array<int, true>                           $seenObjects
     *
     * @return array<array-key, mixed>
     */
    private static function redactObjectWithNeedles(
        #[SensitiveParameter]
        array $data,
        array $needles,
        int $depth,
        array &$seenObjects,
    ): array {
        if ($depth >= self::MAX_REDACT_DEPTH) {
            return ['[max depth reached]'];
        }

        $sanitized = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && isset(self::SENSITIVE_KEY_MAP[strtolower($key)])) {
                $sanitized[$key] = '[REDACTED]';
                continue;
            }
            $sanitized[$key] = self::redactValue($value, $needles, $depth + 1, $seenObjects);
        }

        return $sanitized;
    }

    /**
     * @param array<int|string, array{0: bool, 1: bool}> $needles
     * @param array<int, true>                           $seenObjects
     */
    private static function redactValue(
        #[SensitiveParameter]
        mixed $value,
        array $needles,
        int $depth,
        array &$seenObjects,
    ): mixed {
        if (is_array($value)) {
            return self::redactObjectWithNeedles($value, $needles, $depth, $seenObjects);
        }
        if (is_string($value)) {
            return self::scrubWithNeedles($value, $needles);
        }
        if (!is_object($value)) {
            return $value;
        }

        return self::redactObjectInstance($value, $needles, $depth, $seenObjects);
    }

    /**
     * @param array<int|string, array{0: bool, 1: bool}> $needles
     * @param array<int, true>                           $seenObjects
     */
    private static function redactObjectInstance(
        #[SensitiveParameter]
        object $value,
        array $needles,
        int $depth,
        array &$seenObjects,
    ): mixed {
        if ($value instanceof stdClass) {
            $objectId = spl_object_id($value);
            if (isset($seenObjects[$objectId])) {
                return '[circular stdClass]';
            }
            $seenObjects[$objectId] = true;
            $result = (object) self::redactObjectWithNeedles(get_object_vars($value), $needles, $depth, $seenObjects);
            unset($seenObjects[$objectId]);

            return $result;
        }
        if ($value instanceof BackedEnum) {
            return is_string($value->value) ? self::scrubWithNeedles($value->value, $needles) : $value->value;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }
        if ($value instanceof Stringable) {
            return self::scrubWithNeedles((string) $value, $needles);
        }

        return sprintf('[object %s]', $value::class);
    }

    /**
     * @param array<int|string, array{0: bool, 1: bool}> $needles
     */
    private static function scrubWithNeedles(#[SensitiveParameter] string $text, array $needles): string
    {
        if ($text === '') {
            return '';
        }

        $redacted = $text;
        foreach ($needles as $variant => [$checkLeft, $checkRight]) {
            $redacted = self::replaceSecretVariant($redacted, (string) $variant, $checkLeft, $checkRight);
        }

        return mb_scrub(self::applyHeuristicPatterns($redacted), 'UTF-8');
    }

    private static function applyHeuristicPatterns(#[SensitiveParameter] string $redacted): string
    {
        if (str_contains($redacted, '=')) {
            $redacted = self::safePregReplace(self::QUERY_PATTERN, '$1[REDACTED]', $redacted);
        }
        if (str_contains($redacted, '<')) {
            $redacted = self::redactXmlSecrets($redacted);
        }
        if (str_contains($redacted, ':') && str_contains($redacted, '"')) {
            $redacted = self::safePregReplace(self::JSON_VALUE_PATTERN, '$1"[REDACTED]"', $redacted);
            if (str_contains($redacted, '\"')) {
                $redacted = self::safePregReplace(self::ESCAPED_JSON_VALUE_PATTERN, '$1\"[REDACTED]\"', $redacted);
            }
        }
        if (str_contains($redacted, '@')) {
            $redacted = self::safePregReplace(self::URL_USERINFO_PATTERN, '$1[REDACTED]@', $redacted);
        }
        if (str_contains($redacted, ':')) {
            $redacted = self::safePregReplace(self::AUTH_HEADER_PATTERN, '$1[REDACTED]', $redacted);
        }
        if (str_contains($redacted, 'eyJ')) {
            $redacted = self::safePregReplace(self::JWT_TOKEN_PATTERN, '$1[REDACTED]', $redacted);
        }

        return $redacted;
    }

    private static function redactXmlSecrets(#[SensitiveParameter] string $redacted): string
    {
        $redacted = self::safePregReplace(self::XML_TAG_PATTERN, '<$1$2>[REDACTED]</$1>', $redacted);
        if (stripos($redacted, '<url') === false) {
            return $redacted;
        }

        $replaced = preg_replace_callback(
            self::XML_URL_TAG_PATTERN,
            static fn (array $m): string => '<' . $m[1] . $m[2] . '>' . XmlEscaper::escape(self::redactUrlQuery(html_entity_decode($m[3], \ENT_QUOTES | \ENT_XML1, 'UTF-8'))) . '</' . $m[1] . '>',
            $redacted,
        );

        return $replaced ?? '[REDACTED]';
    }

    private static function safePregReplace(string $pattern, string $replacement, #[SensitiveParameter] string $subject): string
    {
        $replaced = preg_replace($pattern, $replacement, $subject);

        return $replaced ?? '[REDACTED]';
    }

    /**
     * @param list<string> $extraSecrets
     *
     * @return array<int|string, array{0: bool, 1: bool}>
     */
    private static function compileNeedles(?AccountConfig $account, #[SensitiveParameter] array $extraSecrets): array
    {
        $baseNeedles = $account !== null ? self::getAccountNeedles($account) : [];
        if ($extraSecrets === []) {
            return $baseNeedles;
        }

        $needles = $baseNeedles;
        self::mergeCandidatesIntoNeedles($needles, $extraSecrets);
        uksort($needles, static fn (int|string $a, int|string $b): int => strlen((string) $b) <=> strlen((string) $a));

        return $needles;
    }

    /**
     * @return array<int|string, array{0: bool, 1: bool}>
     */
    private static function getAccountNeedles(AccountConfig $account): array
    {
        $cache = self::$accountNeedlesCache;
        if ($cache === null) {
            /** @var WeakMap<AccountConfig, array<int|string, array{0: bool, 1: bool}>> $cache */
            $cache = new WeakMap();
            self::$accountNeedlesCache = $cache;
        }

        if ($cache->offsetExists($account)) {
            return $cache->offsetGet($account);
        }

        $candidates = [
            $account->password,
            $account->apiKey,
            $account->iysApiKey,
            $account->accessToken,
        ];
        if ($account->username !== null && $account->password !== null) {
            $candidates[] = base64_encode($account->username . ':' . $account->password);
        }

        $needles = [];
        self::mergeCandidatesIntoNeedles($needles, $candidates);
        uksort($needles, static fn (int|string $a, int|string $b): int => strlen((string) $b) <=> strlen((string) $a));

        $cache->offsetSet($account, $needles);

        return $needles;
    }

    /**
     * @param array<int|string, array{0: bool, 1: bool}> $needles
     * @param list<?string>                              $candidates
     */
    private static function mergeCandidatesIntoNeedles(array &$needles, #[SensitiveParameter] array $candidates): void
    {
        foreach ($candidates as $secret) {
            if ($secret === null) {
                continue;
            }
            $charLength = self::secretCharLength($secret);
            if ($charLength < 4) {
                continue;
            }
            $isShort = $charLength < 8;
            $checkLeft = $isShort && self::startsWithWordChar($secret);
            $checkRight = $isShort && self::endsWithWordChar($secret);

            foreach (self::buildSecretVariants($secret) as $variant) {
                $prev = $needles[$variant] ?? [true, true];
                $needles[$variant] = [$prev[0] && $checkLeft, $prev[1] && $checkRight];
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function buildSecretVariants(#[SensitiveParameter] string $secret): array
    {
        if (strspn($secret, self::UNRESERVED_ASCII) === strlen($secret)) {
            return [$secret];
        }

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

    private static function replaceSecretVariant(
        #[SensitiveParameter]
        string $text,
        #[SensitiveParameter]
        string $variant,
        bool $checkLeft,
        bool $checkRight,
    ): string {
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

        return $replaced ?? str_replace($variant, '[REDACTED]', $text);
    }

    private static function secretCharLength(#[SensitiveParameter] string $secret): int
    {
        return mb_check_encoding($secret, 'UTF-8') ? mb_strlen($secret, 'UTF-8') : strlen($secret);
    }

    private static function startsWithWordChar(#[SensitiveParameter] string $secret): bool
    {
        if (mb_check_encoding($secret, 'UTF-8')) {
            return preg_match('/^\A[\p{L}\p{N}]/u', $secret) === 1;
        }

        return preg_match('/^\A[A-Za-z0-9\x80-\xFF]/', $secret) === 1;
    }

    private static function endsWithWordChar(#[SensitiveParameter] string $secret): bool
    {
        if (mb_check_encoding($secret, 'UTF-8')) {
            return preg_match('/[\p{L}\p{N}]\z/u', $secret) === 1;
        }

        return preg_match('/[A-Za-z0-9\x80-\xFF]\z/', $secret) === 1;
    }
}
