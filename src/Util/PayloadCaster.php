<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

/**
 * Type-safe scalar extraction helpers for hydrating Response DTOs from Netgsm JSON/XML payloads.
 *
 * Prevents PHP `Array to string conversion` warnings, guards against `(bool) "false" === true`,
 * and accepts integer-valued numeric strings (e.g., `"42"`) returned by loosely typed endpoints.
 *
 * @internal
 */
final class PayloadCaster
{
    public static function toString(mixed $value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return $default;
    }

    public static function toNullableString(mixed $value, bool $trim = false): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }

        $stringValue = (string) $value;
        if ($trim) {
            $stringValue = trim($stringValue);
        }

        return $stringValue === '' ? null : $stringValue;
    }

    public static function toInt(mixed $value, int $default = 0): int
    {
        return self::toNullableInt($value) ?? $default;
    }

    public static function toNullableInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && preg_match('/^(-?)(\d+)\z/', $trimmed, $matches) === 1) {
                $digits = ltrim($matches[2], '0');
                $canonical = $digits === '' ? '0' : $matches[1] . $digits;
                $intValue = (int) $canonical;

                if ((string) $intValue === $canonical) {
                    return $intValue;
                }
            }
        }

        return null;
    }

    public static function toBool(mixed $value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }

        return $default;
    }

    /**
     * @return list<string>
     */
    public static function toStringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $items = [];
        foreach ($value as $item) {
            if (is_string($item) || is_int($item) || is_float($item)) {
                $items[] = (string) $item;
            }
        }

        return $items;
    }
}
