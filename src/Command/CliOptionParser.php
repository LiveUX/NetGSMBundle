<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Command;

use DateTimeImmutable;
use Exception;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Shared CLI option parsing, strict validation, and terminal output sanitization helpers
 * for all LiveUX NetgsmBundle commands.
 *
 * @internal
 */
final class CliOptionParser
{
    private const string ANSI_ESCAPE_PATTERN = '/\x1B(?:\[[0-?]*[ -\/]*[@-~]|\][^\x07\x1B]*(?:\x07|\x1B\\\\)|[@-Z\\\\-_])/';
    private const string UNICODE_CONTROL_PATTERN = '/[\x{0080}-\x{009F}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public static function parseOptionalString(mixed $raw, string $optionName, SymfonyStyle $io): string|false|null
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = is_string($raw)
            ? trim($raw)
            : ((is_int($raw) || (is_float($raw) && is_finite($raw))) ? trim((string) $raw) : '');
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
                : ((is_int($value) || (is_float($value) && is_finite($value))) ? trim((string) $value) : '');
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
            $display = (is_string($raw) || is_int($raw) || (is_float($raw) && is_finite($raw))) ? (string) $raw : '';
            $io->error(sprintf('Invalid integer value "%s" for %s.', self::sanitizeOutput($display, ''), $optionName));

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
            $io->error(sprintf('Invalid date/time "%s" for %s (expected ISO-8601, e.g. 2026-09-01T00:00:00+03:00).', self::sanitizeOutput($trimmed, ''), $optionName));

            return false;
        }

        try {
            $parsed = new DateTimeImmutable($trimmed);
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                $io->error(sprintf('Invalid calendar date "%s" for %s.', self::sanitizeOutput($trimmed, ''), $optionName));

                return false;
            }

            return $parsed;
        } catch (Exception) {
            $io->error(sprintf('Invalid date/time "%s" for %s (expected ISO-8601, e.g. 2026-09-01T00:00:00+03:00).', self::sanitizeOutput($trimmed, ''), $optionName));

            return false;
        }
    }

    /**
     * Strips ANSI CSI/OSC escape sequences, C0/C1 control bytes, and BiDi overrides, and escapes
     * Symfony Console `<tag>` formatting so untrusted remote API strings cannot hijack terminals.
     */
    public static function sanitizeOutput(?string $value, string $fallback = '—'): string
    {
        if ($value === null) {
            return OutputFormatter::escape($fallback);
        }

        $utfClean = mb_scrub($value, 'UTF-8');
        $noAnsi = str_contains($utfClean, "\x1B")
            ? (string) preg_replace(self::ANSI_ESCAPE_PATTERN, '', $utfClean)
            : $utfClean;
        $noC0 = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $noAnsi);
        $noUnicodeControls = (string) preg_replace(self::UNICODE_CONTROL_PATTERN, '', $noC0);

        return OutputFormatter::escape($noUnicodeControls);
    }
}
