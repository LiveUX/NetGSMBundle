<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use DateTimeImmutable;
use DateTimeZone;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Rate-limit metadata parsed from Netgsm HTTP response headers (`RateLimit-*` and `Retry-After`).
 */
final readonly class RateLimitInfo
{
    /** @var list<string> */
    private const array HTTP_DATE_FORMATS = [
        '!D, d M Y H:i:s \G\M\T',
        '!l, d-M-y H:i:s \G\M\T',
        '!D M j H:i:s Y',
        '!D M  j H:i:s Y',
    ];

    public function __construct(
        public ?int $limit = null,
        public ?int $remaining = null,
        public ?int $resetSeconds = null,
        public ?string $policy = null,
        public ?int $retryAfterSeconds = null,
    ) {
    }

    /**
     * Builds a RateLimitInfo instance from lowercased Symfony HttpClient response headers.
     *
     * @param array<array<string>> $headers
     */
    public static function fromResponseHeaders(array $headers, ?DateTimeImmutable $now = null): ?self
    {
        $limit = self::extractNonNegativeInt($headers, 'ratelimit-limit');
        $remaining = self::extractNonNegativeInt($headers, 'ratelimit-remaining');
        $reset = self::extractNonNegativeInt($headers, 'ratelimit-reset');
        $policy = self::extractString($headers, 'ratelimit-policy');
        $retryAfter = self::extractRetryAfter($headers, $now);

        if ($limit === null && $remaining === null && $reset === null && $policy === null && $retryAfter === null) {
            return null;
        }

        return new self(
            limit: $limit,
            remaining: $remaining,
            resetSeconds: $reset,
            policy: $policy,
            retryAfterSeconds: $retryAfter,
        );
    }

    /**
     * @param array<array<string>> $headers
     */
    private static function extractNonNegativeInt(array $headers, string $name): ?int
    {
        $value = self::extractString($headers, $name);
        if ($value === null || !ctype_digit($value)) {
            return null;
        }

        $parsed = PayloadCaster::toNullableInt($value);

        return $parsed !== null && $parsed >= 0 ? $parsed : null;
    }

    /**
     * Parses RFC 9110 `Retry-After` as either delay-seconds (`ctype_digit`) or an RFC 9110 HTTP-date.
     *
     * @param array<array<string>> $headers
     */
    private static function extractRetryAfter(array $headers, ?DateTimeImmutable $now): ?int
    {
        $value = self::extractString($headers, 'retry-after');
        if ($value === null) {
            return null;
        }

        if (ctype_digit($value)) {
            $parsed = PayloadCaster::toNullableInt($value);

            return $parsed !== null && $parsed >= 0 ? $parsed : null;
        }

        if (preg_match('/^-\d+\z/', $value) === 1) {
            return null;
        }

        $retryDate = self::parseHttpDate($value);
        if ($retryDate === null) {
            return null;
        }

        $reference = $now ?? new DateTimeImmutable();

        return max(0, $retryDate->getTimestamp() - $reference->getTimestamp());
    }

    private static function parseHttpDate(string $value): ?DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        foreach (self::HTTP_DATE_FORMATS as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, $value, $utc);
            $errors = DateTimeImmutable::getLastErrors();
            if ($parsed instanceof DateTimeImmutable && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $parsed;
            }
        }

        return null;
    }

    /**
     * @param array<array<string>> $headers
     */
    private static function extractString(array $headers, string $name): ?string
    {
        $values = $headers[$name] ?? null;
        if (!is_array($values) || !isset($values[0])) {
            return null;
        }

        $trimmed = trim($values[0]);

        return $trimmed === '' ? null : $trimmed;
    }
}
