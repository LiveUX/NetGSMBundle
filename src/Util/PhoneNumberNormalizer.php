<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

use LiveUX\NetgsmBundle\Exception\InvalidPhoneNumberException;

/**
 * Normalizes and validates phone numbers according to Netgsm SMS API v3 rules.
 *
 * Supported formats per Netgsm SMS v3 OpenAPI specification:
 * - Standard / Template SMS: Turkish (`+90XXXXXXXXXX` or `90XXXXXXXXXX`) and international
 *   (`+<country><number>`, 9-15 digits, or `-<country><number>`, 9-17 digits).
 * - OTP SMS: Strictly Turkish mobile E.164 (`+905XXXXXXXXX`); landlines and international
 *   numbers are rejected by Netgsm's OTP gateway.
 */
final class PhoneNumberNormalizer
{
    /**
     * Exact SMS recipient validation regex from Netgsm SMS API v3 OpenAPI schema.
     */
    public const string SMS_RECIPIENT_PATTERN = '/^(90\d{10}|-\d{9,17}|\+90\d{10}|\+(?!90)[1-9]\d{8,14})\z/';

    /**
     * Strict Turkish mobile E.164 pattern required by Netgsm `POST /send/otp`.
     */
    public const string OTP_RECIPIENT_PATTERN = '/^\+905\d{9}\z/';

    /**
     * Strict domestic Turkish E.164 pattern (`+90XXXXXXXXXX`) required by Netgsm `/blacklist`.
     */
    public const string BLACKLIST_RECIPIENT_PATTERN = '/^\+90\d{10}\z/';

    /**
     * Normalizes common local or international phone notations into a valid Netgsm SMS v3 recipient.
     *
     * Examples:
     * - `0532 123 45 67` -> `+905321234567`
     * - `5321234567`     -> `+905321234567`
     * - `905321234567`   -> `+905321234567`
     * - `00905321234567` -> `+905321234567`
     * - `+49 151 2345678` -> `+491512345678`
     * - `-491512345678`  -> `-491512345678`
     *
     * @throws InvalidPhoneNumberException when the input cannot be converted to a valid Netgsm recipient
     */
    public static function toSmsRecipient(string $phone): string
    {
        $trimmed = trim($phone);
        if ($trimmed === '') {
            throw new InvalidPhoneNumberException('Phone number cannot be empty.');
        }

        // Preserve Netgsm's legacy international leading-dash format if explicitly provided.
        if (str_starts_with($trimmed, '-')) {
            $rest = substr($trimmed, 1);
            if (preg_match('/^\d[\d\s().\/-]*\z/', $rest) !== 1) {
                throw new InvalidPhoneNumberException(sprintf('Invalid international Netgsm phone number "%s".', $phone));
            }

            $digits = preg_replace('/\D+/', '', $rest) ?? '';
            $candidate = '-' . $digits;
            if (self::isValidSmsRecipient($candidate)) {
                return $candidate;
            }

            throw new InvalidPhoneNumberException(sprintf('Invalid international Netgsm phone number "%s".', $phone));
        }

        if (preg_match('/^[+]?[\d\s().\/-]+\z/', $trimmed) !== 1) {
            throw new InvalidPhoneNumberException(sprintf('Phone number "%s" contains invalid characters.', $phone));
        }

        $candidate = self::normalizeToE164($trimmed);
        if (!self::isValidSmsRecipient($candidate)) {
            throw new InvalidPhoneNumberException(sprintf('Phone number "%s" could not be normalized to a valid Netgsm SMS v3 recipient (expected +90XXXXXXXXXX or E.164 international format).', $phone));
        }

        return $candidate;
    }

    /**
     * Normalizes a Turkish mobile phone number to the strict `+905XXXXXXXXX` format required by `POST /send/otp`.
     *
     * @throws InvalidPhoneNumberException when the number is not a valid Turkish mobile number
     */
    public static function toOtpRecipient(string $phone): string
    {
        $trimmed = trim($phone);
        if ($trimmed === '') {
            throw new InvalidPhoneNumberException('OTP recipient phone number cannot be empty.');
        }

        if (str_starts_with($trimmed, '-') || preg_match('/^[+]?[\d\s().\/-]+\z/', $trimmed) !== 1) {
            throw new InvalidPhoneNumberException(sprintf('OTP recipient "%s" must be a valid Turkish mobile number in E.164 format (+905XXXXXXXXX).', $phone));
        }

        $candidate = self::normalizeToE164($trimmed);
        if (!self::isValidOtpRecipient($candidate)) {
            throw new InvalidPhoneNumberException(sprintf('OTP recipient "%s" must be a valid Turkish mobile number in E.164 format (+905XXXXXXXXX).', $phone));
        }

        return $candidate;
    }

    /**
     * Checks whether a string already satisfies Netgsm SMS v3 recipient formatting without transformation.
     */
    public static function isValidSmsRecipient(string $phone): bool
    {
        return preg_match(self::SMS_RECIPIENT_PATTERN, $phone) === 1;
    }

    /**
     * Checks whether a string satisfies Netgsm OTP v3 strict Turkish mobile E.164 formatting.
     */
    public static function isValidOtpRecipient(string $phone): bool
    {
        return preg_match(self::OTP_RECIPIENT_PATTERN, $phone) === 1;
    }

    /**
     * Normalizes a domestic Turkish phone number to the strict `+90XXXXXXXXXX` format required by `/blacklist`.
     *
     * @throws InvalidPhoneNumberException when the number is empty, malformed, or non-Turkish
     */
    public static function toBlacklistNumber(string $phone): string
    {
        $trimmed = trim($phone);
        if ($trimmed === '') {
            throw new InvalidPhoneNumberException('Blacklist phone number cannot be empty.');
        }

        if (str_starts_with($trimmed, '-') || preg_match('/^[+]?[\d\s().\/-]+\z/', $trimmed) !== 1) {
            throw new InvalidPhoneNumberException(sprintf('Blacklist phone number "%s" must be a domestic Turkish number in +90XXXXXXXXXX format.', $phone));
        }

        $candidate = self::normalizeToE164($trimmed);
        if (!self::isValidBlacklistNumber($candidate)) {
            throw new InvalidPhoneNumberException(sprintf('Blacklist phone number "%s" must be a domestic Turkish number in +90XXXXXXXXXX format (international numbers are not accepted by Netgsm /blacklist).', $phone));
        }

        return $candidate;
    }

    /**
     * Checks whether a string satisfies Netgsm `/blacklist` domestic E.164 (`+90XXXXXXXXXX`) formatting.
     */
    public static function isValidBlacklistNumber(string $phone): bool
    {
        return preg_match(self::BLACKLIST_RECIPIENT_PATTERN, $phone) === 1;
    }

    private static function normalizeToE164(string $raw): string
    {
        $hasPlus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if ($digits === '') {
            return '';
        }

        if ($hasPlus) {
            return '+' . $digits;
        }

        if (str_starts_with($digits, '00') && strlen($digits) > 2) {
            return '+' . substr($digits, 2);
        }

        // Local 11-digit Turkish format: 05XXXXXXXXX or 02XXXXXXXXX
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return '+90' . substr($digits, 1);
        }

        // Local 10-digit Turkish format without leading zero (mobile 5xx, geo 2xx/3xx/4xx, non-geo 8xx)
        if (strlen($digits) === 10 && preg_match('/^[23458]\d{9}$/', $digits) === 1) {
            return '+90' . $digits;
        }

        // Domestic 12-digit format with country code: 905XXXXXXXXX
        if (strlen($digits) === 12 && str_starts_with($digits, '90')) {
            return '+' . $digits;
        }

        return '+' . $digits;
    }
}
