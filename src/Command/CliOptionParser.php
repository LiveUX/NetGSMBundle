<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Command;

use DateTimeImmutable;
use Exception;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Shared CLI option parsing and strict validation helpers for all LiveUX NetgsmBundle commands.
 *
 * @internal
 */
final class CliOptionParser
{
    public static function parseOptionalString(mixed $raw, string $optionName, SymfonyStyle $io): string|false|null
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = is_string($raw)
            ? trim($raw)
            : ((is_int($raw) || is_float($raw)) ? trim((string) $raw) : '');
        if ($trimmed === '') {
            $io->error(sprintf('Option %s cannot be empty.', $optionName));

            return false;
        }

        return $trimmed;
    }

    /**
     * @return list<string>|false
     */
    public static function parseNonEmptyList(mixed $raw, string $optionName, SymfonyStyle $io): array|false
    {
        if (!is_array($raw) || $raw === []) {
            return [];
        }

        $items = [];
        foreach ($raw as $value) {
            $trimmed = is_string($value)
                ? trim($value)
                : ((is_int($value) || is_float($value)) ? trim((string) $value) : '');
            if ($trimmed === '') {
                $io->error(sprintf('Option %s cannot contain empty values.', $optionName));

                return false;
            }
            $items[] = $trimmed;
        }

        return $items;
    }

    public static function parseBoundedInt(mixed $raw, string $optionName, int $min, ?int $max, SymfonyStyle $io): int|false
    {
        $trimmed = is_string($raw) ? trim($raw) : (is_int($raw) ? (string) $raw : '');
        $parsed = $trimmed !== '' && ctype_digit($trimmed) ? PayloadCaster::toNullableInt($trimmed) : null;

        if ($parsed === null) {
            $io->error(sprintf('Invalid integer value "%s" for %s.', is_scalar($raw) ? (string) $raw : '', $optionName));

            return false;
        }

        if ($parsed < $min || ($max !== null && $parsed > $max)) {
            $range = $max !== null ? sprintf('%d-%d', $min, $max) : sprintf('>= %d', $min);
            $io->error(sprintf('Value %d for %s is out of range (expected %s).', $parsed, $optionName, $range));

            return false;
        }

        return $parsed;
    }

    public static function parseOptionalBoundedInt(mixed $raw, string $optionName, int $min, ?int $max, SymfonyStyle $io): int|false|null
    {
        if ($raw === null) {
            return null;
        }

        return self::parseBoundedInt($raw, $optionName, $min, $max, $io);
    }

    public static function parseOptionalDate(mixed $raw, string $optionName, SymfonyStyle $io): DateTimeImmutable|false|null
    {
        $trimmed = self::parseOptionalString($raw, $optionName, $io);
        if ($trimmed === null || $trimmed === false) {
            return $trimmed;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $trimmed) !== 1) {
            $io->error(sprintf('Invalid date/time "%s" for %s (expected ISO-8601, e.g. 2026-09-01T00:00:00+03:00).', $trimmed, $optionName));

            return false;
        }

        try {
            $parsed = new DateTimeImmutable($trimmed);
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                $io->error(sprintf('Invalid calendar date "%s" for %s.', $trimmed, $optionName));

                return false;
            }

            return $parsed;
        } catch (Exception) {
            $io->error(sprintf('Invalid date/time "%s" for %s (expected ISO-8601, e.g. 2026-09-01T00:00:00+03:00).', $trimmed, $optionName));

            return false;
        }
    }
}
