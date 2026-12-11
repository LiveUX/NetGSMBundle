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
 * - Blacklist: Strictly domestic Turkish E.164 (`+90XXXXXXXXXX`).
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

    private const string ALLOWED_FORMATTING_CHARS = '0123456789 ()./-';
    private const int MAX_INPUT_BYTES = 64;

    /**
     * Normalizes common local or international phone notations into a valid Netgsm SMS v3 recipient.
     *
     * @throws InvalidPhoneNumberException when the input cannot be converted to a valid Netgsm recipient
     */
    public static function toSmsRecipient(string $phone): string
    {
        $trimmed = trim($phone);
        if ($trimmed === '') {
            throw new InvalidPhoneNumberException('Phone number cannot be empty.');
        }

        if (strlen($trimmed) > self::MAX_INPUT_BYTES) {
            throw new InvalidPhoneNumberException(sprintf('Phone number "%s" exceeds maximum length.', self::safeExcerpt($phone)));
        }

        $fastTurkish = self::tryFastDomesticE164($trimmed);
        if ($fastTurkish !== null) {
            return $fastTurkish;
        }

        // Preserve Netgsm's legacy international leading-dash format if explicitly provided.
        if ($trimmed[0] === '-') {
            return self::normalizeLegacyDashInternational($trimmed, $phone);
        }

        $fastInternational = self::tryFastInternationalE164($trimmed);
        if ($fastInternational !== null) {
            return $fastInternational;
        }

        if (!self::hasOnlyAllowedCharacters($trimmed)) {
            throw new InvalidPhoneNumberException(sprintf('Phone number "%s" contains invalid characters.', self::safeExcerpt($phone)));
        }

        $candidate = self::normalizeToE164($trimmed);
        if (!self::isValidSmsRecipient($candidate)) {
            throw new InvalidPhoneNumberException(sprintf('Phone number "%s" could not be normalized to a valid Netgsm SMS v3 recipient (expected +90XXXXXXXXXX or E.164 international format).', self::safeExcerpt($phone)));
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

        if (strlen($trimmed) > self::MAX_INPUT_BYTES) {
            throw new InvalidPhoneNumberException(sprintf('OTP recipient "%s" must be a valid Turkish mobile number in E.164 format (+905XXXXXXXXX).', self::safeExcerpt($phone)));
        }

        $fastTurkish = self::tryFastDomesticE164($trimmed);
        if ($fastTurkish !== null) {
            if ($fastTurkish[3] === '5') {
                return $fastTurkish;
            }

            throw new InvalidPhoneNumberException(sprintf('OTP recipient "%s" must be a valid Turkish mobile number in E.164 format (+905XXXXXXXXX).', self::safeExcerpt($phone)));
        }

        if ($trimmed[0] === '-' || !self::hasOnlyAllowedCharacters($trimmed)) {
            throw new InvalidPhoneNumberException(sprintf('OTP recipient "%s" must be a valid Turkish mobile number in E.164 format (+905XXXXXXXXX).', self::safeExcerpt($phone)));
        }

        $candidate = self::normalizeToE164($trimmed);
        if (!self::isValidOtpRecipient($candidate)) {
            throw new InvalidPhoneNumberException(sprintf('OTP recipient "%s" must be a valid Turkish mobile number in E.164 format (+905XXXXXXXXX).', self::safeExcerpt($phone)));
        }

        return $candidate;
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

        if (strlen($trimmed) > self::MAX_INPUT_BYTES) {
            throw new InvalidPhoneNumberException(sprintf('Blacklist phone number "%s" must be a domestic Turkish number in +90XXXXXXXXXX format.', self::safeExcerpt($phone)));
        }

        $fastTurkish = self::tryFastDomesticE164($trimmed);
        if ($fastTurkish !== null) {
            return $fastTurkish;
        }

        if ($trimmed[0] === '-' || !self::hasOnlyAllowedCharacters($trimmed)) {
            throw new InvalidPhoneNumberException(sprintf('Blacklist phone number "%s" must be a domestic Turkish number in +90XXXXXXXXXX format.', self::safeExcerpt($phone)));
        }

        $candidate = self::normalizeToE164($trimmed);
        if (!self::isValidBlacklistNumber($candidate)) {
            throw new InvalidPhoneNumberException(sprintf('Blacklist phone number "%s" must be a domestic Turkish number in +90XXXXXXXXXX format (international numbers are not accepted by Netgsm /blacklist).', self::safeExcerpt($phone)));
        }

        return $candidate;
    }

    /**
     * Checks whether a string already satisfies Netgsm SMS v3 recipient formatting without transformation.
     */
    public static function isValidSmsRecipient(string $phone): bool
    {
        if (self::isValidBlacklistNumber($phone)) {
            return true;
        }

        $len = strlen($phone);
        if ($len === 12 && str_starts_with($phone, '90') && strspn($phone, '0123456789', 2) === 10) {
            return true;
        }

        if ($len >= 10 && $len <= 18 && $phone[0] === '-' && strspn($phone, '0123456789', 1) === $len - 1) {
            return true;
        }

        return $len >= 10
            && $len <= 16
            && $phone[0] === '+'
            && $phone[1] >= '1'
            && $phone[1] <= '9'
            && !str_starts_with($phone, '+90')
            && strspn($phone, '0123456789', 1) === $len - 1;
    }

    /**
     * Checks whether a string satisfies Netgsm OTP v3 strict Turkish mobile E.164 formatting.
     */
    public static function isValidOtpRecipient(string $phone): bool
    {
        return strlen($phone) === 13
            && str_starts_with($phone, '+905')
            && strspn($phone, '0123456789', 4) === 9;
    }

    /**
     * Checks whether a string satisfies Netgsm `/blacklist` domestic E.164 (`+90XXXXXXXXXX`) formatting.
     */
    public static function isValidBlacklistNumber(string $phone): bool
    {
        return strlen($phone) === 13
            && str_starts_with($phone, '+90')
            && strspn($phone, '0123456789', 3) === 10;
    }

    /**
     * Zero-alloc C-level fast-path for clean Turkish phone numbers (`+90XXXXXXXXXX`, `05XXXXXXXXX`, `5XXXXXXXXX`, `90XXXXXXXXXX`).
     */
    private static function tryFastDomesticE164(string $trimmed): ?string
    {
        $len = strlen($trimmed);
        if ($len === 13 && str_starts_with($trimmed, '+90') && strspn($trimmed, '0123456789', 3) === 10) {
            return $trimmed;
        }

        if (strspn($trimmed, '0123456789') !== $len) {
            return null;
        }

        if ($len === 11 && $trimmed[0] === '0') {
            return '+90' . substr($trimmed, 1);
        }

        if ($len === 10 && in_array($trimmed[0], ['2', '3', '4', '5', '8'], true)) {
            return '+90' . $trimmed;
        }

        if ($len === 12 && str_starts_with($trimmed, '90')) {
            return '+' . $trimmed;
        }

        return null;
    }

    private static function tryFastInternationalE164(string $trimmed): ?string
    {
        $len = strlen($trimmed);
        if (
            $len >= 10
            && $len <= 16
            && $trimmed[0] === '+'
            && $trimmed[1] >= '1'
            && $trimmed[1] <= '9'
            && !str_starts_with($trimmed, '+90')
            && strspn($trimmed, '0123456789', 1) === $len - 1
        ) {
            return $trimmed;
        }

        return null;
    }

    private static function normalizeLegacyDashInternational(string $trimmed, string $original): string
    {
        $len = strlen($trimmed);
        if ($len >= 10 && $len <= 18 && strspn($trimmed, '0123456789', 1) === $len - 1) {
            return $trimmed;
        }

        if ($len < 2 || $trimmed[1] < '0' || $trimmed[1] > '9' || strspn($trimmed, self::ALLOWED_FORMATTING_CHARS, 1) !== $len - 1) {
            throw new InvalidPhoneNumberException(sprintf('Invalid international Netgsm phone number "%s".', self::safeExcerpt($original)));
        }

        $digits = str_replace([' ', '(', ')', '.', '/', '-'], '', substr($trimmed, 1));
        $candidate = '-' . $digits;
        if (self::isValidSmsRecipient($candidate)) {
            return $candidate;
        }

        throw new InvalidPhoneNumberException(sprintf('Invalid international Netgsm phone number "%s".', self::safeExcerpt($original)));
    }

    private static function hasOnlyAllowedCharacters(string $trimmed): bool
    {
        $offset = $trimmed[0] === '+' ? 1 : 0;
        $remaining = strlen($trimmed) - $offset;

        return $remaining > 0 && strspn($trimmed, self::ALLOWED_FORMATTING_CHARS, $offset) === $remaining;
    }

    private static function normalizeToE164(string $raw): string
    {
        $hasPlus = $raw[0] === '+';
        $digits = str_replace(['+', ' ', '(', ')', '.', '/', '-'], '', $raw);

        if ($digits === '') {
            return '';
        }

        if ($hasPlus) {
            return '+' . $digits;
        }

        $len = strlen($digits);
        if ($len > 2 && str_starts_with($digits, '00')) {
            return '+' . substr($digits, 2);
        }

        if ($len === 11 && $digits[0] === '0') {
            return '+90' . substr($digits, 1);
        }

        if ($len === 10 && in_array($digits[0], ['2', '3', '4', '5', '8'], true)) {
            return '+90' . $digits;
        }

        return '+' . $digits;
    }

    private static function safeExcerpt(string $phone): string
    {
        return SecretRedactor::sanitizeLogScalar($phone, null, 64) ?? '';
    }
}
