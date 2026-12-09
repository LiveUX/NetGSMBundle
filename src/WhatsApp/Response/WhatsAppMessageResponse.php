<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Response;

use DateTimeImmutable;
use DateTimeZone;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMessageStatus;

/**
 * Normalized WhatsApp message record returned across send endpoints and `POST /messages/list`.
 *
 * Important Netgsm date-format note: Netgsm WhatsApp responses format `created_at`, `updated_at`,
 * and `view_at` as **`YYYY-DD-MM HH:mm:ss`** (year-day-month in Turkey time, NOT `YYYY-MM-DD`).
 * Prefer {@see self::getCreatedAt()}, {@see self::getUpdatedAt()}, and {@see self::getViewAt()}
 * instead of passing `$createdAtRaw` directly to `new DateTimeImmutable()`.
 */
final readonly class WhatsAppMessageResponse
{
    /**
     * @param string|null          $createdAtRaw Raw Netgsm timestamp in `YYYY-DD-MM HH:mm:ss` (year-day-month) format
     * @param array<string, mixed> $rawData
     * @param string|null          $updatedAtRaw Raw Netgsm timestamp in `YYYY-DD-MM HH:mm:ss` (year-day-month) format
     * @param string|null          $viewAtRaw    Raw Netgsm timestamp in `YYYY-DD-MM HH:mm:ss` (year-day-month) format
     */
    public function __construct(
        public ?string $id,
        public ?string $to,
        public ?string $from,
        public ?string $fromUserId,
        public ?string $toUserId,
        public ?string $profileName,
        public ?string $username,
        public ?WhatsAppMessageStatus $status,
        public ?string $component,
        public ?string $textMessage,
        public ?string $createdAtRaw,
        public array $rawData,
        public ?string $updatedAtRaw = null,
        public ?string $viewAtRaw = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payload Either the full response envelope or an inner `data`/`row` object
     */
    public static function fromArray(array $payload): self
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        if (is_array($data['data'] ?? null) && !isset($data['id']) && !isset($data['messages'])) {
            $data = $data['data'];
        }
        $textBlock = is_array($data['text'] ?? null) ? $data['text'] : [];
        $rawText = $textBlock['message'] ?? $textBlock['body'] ?? (is_string($data['text'] ?? null) ? $data['text'] : null);

        return new self(
            id: self::extractMessageId($data),
            to: self::nullableString($data['to'] ?? null),
            from: self::nullableString($data['from'] ?? null),
            fromUserId: self::nullableString($data['from_user_id'] ?? null),
            toUserId: self::nullableString($data['to_user_id'] ?? null),
            profileName: self::nullableString($data['profile_name'] ?? null),
            username: self::nullableString($data['username'] ?? null),
            status: is_string($data['status'] ?? null) ? WhatsAppMessageStatus::tryFrom(strtolower(trim($data['status']))) : null,
            component: self::nullableString($data['component'] ?? null),
            textMessage: self::nullableString($rawText),
            createdAtRaw: self::nullableString($data['created_at'] ?? null),
            rawData: $data,
            updatedAtRaw: self::nullableString($data['updated_at'] ?? null),
            viewAtRaw: self::nullableString($data['view_at'] ?? null),
        );
    }

    /**
     * Parses `$createdAtRaw` using Netgsm's `YYYY-DD-MM HH:mm:ss` format in `Europe/Istanbul` time.
     */
    public function getCreatedAt(): ?DateTimeImmutable
    {
        return self::parseNetgsmWhatsAppDate($this->createdAtRaw);
    }

    /**
     * Parses `$updatedAtRaw` using Netgsm's `YYYY-DD-MM HH:mm:ss` format in `Europe/Istanbul` time.
     */
    public function getUpdatedAt(): ?DateTimeImmutable
    {
        return self::parseNetgsmWhatsAppDate($this->updatedAtRaw);
    }

    /**
     * Parses `$viewAtRaw` using Netgsm's `YYYY-DD-MM HH:mm:ss` format in `Europe/Istanbul` time.
     */
    public function getViewAt(): ?DateTimeImmutable
    {
        return self::parseNetgsmWhatsAppDate($this->viewAtRaw);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function extractMessageId(array $data): ?string
    {
        $direct = self::nullableString($data['id'] ?? null);
        if ($direct !== null) {
            return $direct;
        }
        if (isset($data['messages'][0]['id'])) {
            $nested = self::nullableString($data['messages'][0]['id']);
            if ($nested !== null) {
                return $nested;
            }
        }
        if (isset($data['data']['messages'][0]['id'])) {
            return self::nullableString($data['data']['messages'][0]['id']);
        }

        return null;
    }

    private static function parseNetgsmWhatsAppDate(?string $raw): ?DateTimeImmutable
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || str_starts_with($trimmed, '0000-00-00')) {
            return null;
        }

        $tz = new DateTimeZone(DateTimeFormatter::TURKEY_TIMEZONE);
        foreach (['!Y-d-m H:i:s', '!Y-m-d H:i:s'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, $trimmed, $tz);
            $errors = DateTimeImmutable::getLastErrors();
            if ($parsed instanceof DateTimeImmutable && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $parsed;
            }
        }

        return null;
    }

    private static function nullableString(mixed $value): ?string
    {
        return PayloadCaster::toNullableString($value);
    }
}
