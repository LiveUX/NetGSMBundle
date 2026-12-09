<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

/**
 * Safely parses numeric and Turkish-decimal string amounts returned by Netgsm `/balance`.
 *
 * Netgsm returns amounts either as JSON numbers (`277`, `242.5`), numeric strings (`"767"`),
 * thousands-grouped integers (`"1.250.000"`, `"1,250,000"`), or Turkish comma-formatted credit
 * strings (`"92,150"` = `92.15` TRY, `"1.250,50"` = `1250.5` TRY).
 */
final class DecimalParser
{
    /**
     * Converts a raw Netgsm amount value into a float when numeric, or `null` if unavailable or malformed.
     */
    public static function parseNullableFloat(mixed $raw): ?float
    {
        if (is_int($raw)) {
            return (float) $raw;
        }

        if (is_float($raw)) {
            return is_finite($raw) ? $raw : null;
        }

        if (!is_string($raw)) {
            return null;
        }

        $normalized = self::normalizeDecimalString(trim($raw));
        if ($normalized === null) {
            return null;
        }

        $float = (float) $normalized;

        return is_finite($float) ? $float : null;
    }

    private static function normalizeDecimalString(string $trimmed): ?string
    {
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^[+-]?\d+(?:\.\d+)?\z/', $trimmed) === 1) {
            return $trimmed;
        }

        if (preg_match('/^[+-]?\d+,\d+\z/', $trimmed) === 1) {
            return str_replace(',', '.', $trimmed);
        }

        if (preg_match('/^[+-]?\d{1,3}(?:\.\d{3}){2,}\z/', $trimmed) === 1) {
            return str_replace('.', '', $trimmed);
        }

        if (preg_match('/^[+-]?\d{1,3}(?:,\d{3}){2,}\z/', $trimmed) === 1) {
            return str_replace(',', '', $trimmed);
        }

        if (preg_match('/^[+-]?\d{1,3}(?:,\d{3})+\.\d+\z/', $trimmed) === 1) {
            return str_replace(',', '', $trimmed);
        }

        if (preg_match('/^[+-]?\d{1,3}(?:\.\d{3})+,\d+\z/', $trimmed) === 1) {
            return str_replace(',', '.', str_replace('.', '', $trimmed));
        }

        return null;
    }
}
