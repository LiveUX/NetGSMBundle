<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;

/**
 * Shared response parsers and report-window validators for Netgsm's legacy Voice Message & Fax endpoints.
 *
 * @internal
 */
final class LegacyResponseParser
{
    /**
     * Checks that a plain-text legacy response represents a positive numeric job/bulk/audio ID (>101, 64-bit+ safe).
     */
    public static function isValidNumericId(string $raw): bool
    {
        if ($raw === '' || !ctype_digit($raw)) {
            return false;
        }

        $stripped = ltrim($raw, '0');
        if ($stripped === '') {
            return false;
        }

        return strlen($stripped) > 3 || (int) $stripped > 101;
    }

    /**
     * Checks whether a whitespace-delimited report token looks like a recipient phone number (7-16 digits, optional leading `+`).
     */
    public static function isPhoneLikeToken(string $token): bool
    {
        $digits = str_starts_with($token, '+') ? substr($token, 1) : $token;
        $len = strlen($digits);

        return $len >= 7 && $len <= 16 && strspn($digits, '0123456789') === $len;
    }

    /**
     * Splits a trimmed legacy report line into whitespace-delimited tokens using a C `explode(' ')` fast-path.
     *
     * @return list<string>
     */
    public static function splitWhitespaceTokens(string $line): array
    {
        if (!str_contains($line, "\t") && !str_contains($line, '  ') && !str_contains($line, "\r")) {
            return explode(' ', $line);
        }

        $parts = preg_split('/\s+/', $line);

        return is_array($parts) ? $parts : [];
    }

    /**
     * True `O(1)` memory cursor generator over `<br>`- or newline-delimited Netgsm legacy responses.
     *
     * @return iterable<string>
     */
    public static function iterateLines(string $raw): iterable
    {
        $normalized = stripos($raw, '<br') !== false
            ? (string) preg_replace('/<br\s*\/?>/i', "\n", $raw)
            : $raw;

        $length = strlen($normalized);
        $offset = 0;

        while ($offset < $length) {
            $newlinePos = strpos($normalized, "\n", $offset);
            if ($newlinePos === false) {
                $rawLine = substr($normalized, $offset);
                $offset = $length;
            } else {
                $rawLine = substr($normalized, $offset, $newlinePos - $offset);
                $offset = $newlinePos + 1;
            }

            $trimmed = trim($rawLine);
            if ($trimmed !== '') {
                yield $trimmed;
            }
        }
    }

    /**
     * Validates mutual exclusivity and formatting of `bulkIds` vs `startAt`/`stopAt` on Voice & Fax report queries.
     *
     * @param array<int|string, string> $bulkIds
     *
     * @return array{0: list<string>, 1: ?DateTimeImmutable, 2: ?DateTimeImmutable}
     */
    public static function validateReportWindow(
        array $bulkIds,
        ?DateTimeInterface $startAt,
        ?DateTimeInterface $stopAt,
        string $className,
    ): array {
        $normalizedBulkIds = [];
        foreach ($bulkIds as $bulkId) {
            $trimmedBulkId = trim($bulkId);
            if ($trimmedBulkId === '' || str_contains($trimmedBulkId, ',') || preg_match('/[\s\x00-\x1F\x7F]/', $trimmedBulkId) === 1) {
                throw new ConfigurationException(sprintf('%s bulkIds cannot be empty or contain commas/whitespace/control characters.', $className));
            }
            $normalizedBulkIds[] = $trimmedBulkId;
        }

        if (($startAt === null) !== ($stopAt === null)) {
            throw new ConfigurationException(sprintf('%s requires both startAt and stopAt when querying by date range.', $className));
        }

        if ($normalizedBulkIds !== [] && $startAt !== null) {
            throw new ConfigurationException(sprintf('%s cannot combine bulkIds with startAt/stopAt date range filters.', $className));
        }

        if ($normalizedBulkIds === [] && $startAt === null) {
            throw new ConfigurationException(sprintf('%s requires either at least one bulkId or both startAt and stopAt.', $className));
        }

        $turkeyStart = $startAt !== null ? DateTimeFormatter::toTurkeyTime($startAt) : null;
        $turkeyStop = $stopAt !== null ? DateTimeFormatter::toTurkeyTime($stopAt) : null;

        if ($turkeyStart !== null && $turkeyStop !== null && $turkeyStop < $turkeyStart) {
            throw new ConfigurationException(sprintf('%s stopAt cannot be earlier than startAt.', $className));
        }

        return [$normalizedBulkIds, $turkeyStart, $turkeyStop];
    }
}
