<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;

/**
 * Formats and parses timestamps exchanged with Netgsm REST v3, IYS, WhatsApp, Legacy APIs, and webhooks.
 *
 * Netgsm REST v3 endpoints expect and emit ISO-8601 timestamps with explicit timezone offsets
 * (e.g. `2026-09-10T09:00:00+03:00`), whereas IYS, WhatsApp, Voice/Fax/Landline, and webhooks
 * evaluate non-ISO timestamps in Turkey time (`Europe/Istanbul`, UTC+3).
 */
final class DateTimeFormatter
{
    public const string TURKEY_TIMEZONE = 'Europe/Istanbul';

    /**
     * Converts any DateTimeInterface into an immutable instance in Turkey time (`Europe/Istanbul`).
     */
    public static function toTurkeyTime(DateTimeInterface $dateTime): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($dateTime)
            ->setTimezone(new DateTimeZone(self::TURKEY_TIMEZONE));
    }

    /**
     * Formats any DateTimeInterface in Turkey time (`Europe/Istanbul`) using the given PHP date format.
     */
    public static function formatTurkey(DateTimeInterface $dateTime, string $format): string
    {
        return self::toTurkeyTime($dateTime)->format($format);
    }

    /**
     * Formats a DateTimeInterface into ISO-8601 with explicit numeric timezone offset.
     */
    public static function formatIso8601(DateTimeInterface $dateTime): string
    {
        return $dateTime->format(DateTimeInterface::ATOM);
    }

    /**
     * Parses a nullable ISO-8601 timestamp returned by Netgsm REST API v3 responses.
     */
    public static function parseNullableIso8601(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || str_starts_with($trimmed, '0000-00-00') || preg_match('/^\d{4}-\d{2}-\d{2}/', $trimmed) !== 1) {
            return null;
        }

        try {
            $parsed = new DateTimeImmutable($trimmed);
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                return null;
            }

            return $parsed;
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Parses a `Y-m-d H:i:s` timestamp emitted by Netgsm webhook callbacks in Turkey time (`Europe/Istanbul`).
     */
    public static function parseWebhookDateTime(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || str_starts_with($trimmed, '0000-00-00')) {
            return null;
        }

        $tz = new DateTimeZone(self::TURKEY_TIMEZONE);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $trimmed, $tz);
        $errors = DateTimeImmutable::getLastErrors();
        if ($parsed instanceof DateTimeImmutable && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
            return $parsed;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}\z/', $trimmed) === 1) {
            return null;
        }

        if (preg_match('/^(?:\d{4}-\d{2}-\d{2}|\d{2}\.\d{2}\.\d{4})/', $trimmed) !== 1) {
            return null;
        }

        try {
            $fallback = new DateTimeImmutable($trimmed, $tz);
            $fallbackErrors = DateTimeImmutable::getLastErrors();
            if ($fallbackErrors !== false && ($fallbackErrors['warning_count'] > 0 || $fallbackErrors['error_count'] > 0)) {
                return null;
            }

            return $fallback;
        } catch (Exception) {
            return null;
        }
    }
}
