<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook\Payload;

use DateTimeImmutable;
use Exception;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMessageStatus;

/**
 * Parsed Netgsm WhatsApp webhook callback distinguishing outbound sent (`sent`),
 * delivery/read status (`status`), and inbound user messages (`inbound`).
 */
final readonly class WhatsAppWebhookPayload
{
    public const string KIND_SENT = 'sent';
    public const string KIND_STATUS = 'status';
    public const string KIND_INBOUND = 'inbound';

    private const int MAX_UNIX_TIMESTAMP = 253402300799; // 9999-12-31T23:59:59Z

    /** @var list<string> */
    private const array INBOUND_PAYLOAD_KEYS = [
        'type',
        'text',
        'image',
        'video',
        'audio',
        'document',
        'location',
        'interactive',
        'button',
        'reaction',
        'contacts',
        'sticker',
        'order',
    ];

    /**
     * @param array<string, mixed> $rawData
     */
    public function __construct(
        public string $kind,
        public string $id,
        public ?DateTimeImmutable $occurredAt,
        public ?string $from,
        public ?string $to,
        public ?string $fromUserId,
        public ?string $recipientId,
        public ?string $recipientUserId,
        public ?string $messageType,
        public ?WhatsAppMessageStatus $status,
        public ?string $textBody,
        public array $rawData,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $kind = self::detectKind($data);
        $textBlock = is_array($data['text'] ?? null) ? $data['text'] : [];
        $rawStatus = PayloadCaster::toNullableString($data['status'] ?? null, trim: true);

        return new self(
            kind: $kind,
            id: PayloadCaster::toString($data['id'] ?? null),
            occurredAt: self::parseTimestamp($data['timestamp'] ?? null),
            from: PayloadCaster::toNullableString($data['from'] ?? null),
            to: PayloadCaster::toNullableString($data['to'] ?? null),
            fromUserId: PayloadCaster::toNullableString($data['from_user_id'] ?? null),
            recipientId: PayloadCaster::toNullableString($data['recipient_id'] ?? null),
            recipientUserId: PayloadCaster::toNullableString($data['recipient_user_id'] ?? null),
            messageType: PayloadCaster::toNullableString($data['type'] ?? null),
            status: $rawStatus !== null ? WhatsAppMessageStatus::tryFrom(strtolower($rawStatus)) : null,
            textBody: is_string($textBlock['body'] ?? null) ? $textBlock['body'] : PayloadCaster::toNullableString($textBlock['body'] ?? null),
            rawData: $data,
        );
    }

    public function isStatusUpdate(): bool
    {
        return $this->kind === self::KIND_STATUS;
    }

    public function isInbound(): bool
    {
        return $this->kind === self::KIND_INBOUND;
    }

    public function isOutboundSent(): bool
    {
        return $this->kind === self::KIND_SENT;
    }

    /**
     * Returns the tapped quick-reply or interactive button label when present on inbound button/interactive callbacks.
     */
    public function getButtonText(): ?string
    {
        if (is_array($this->rawData['button'] ?? null)) {
            $text = PayloadCaster::toNullableString($this->rawData['button']['text'] ?? null);
            if ($text !== null) {
                return $text;
            }
        }

        if (is_array($this->rawData['interactive'] ?? null)) {
            $reply = $this->rawData['interactive']['button_reply'] ?? $this->rawData['interactive']['list_reply'] ?? null;
            if (is_array($reply)) {
                return PayloadCaster::toNullableString($reply['title'] ?? null);
            }
        }

        return null;
    }

    /**
     * Returns the tapped quick-reply payload or interactive reply ID when present on inbound callbacks.
     */
    public function getButtonPayload(): ?string
    {
        if (is_array($this->rawData['button'] ?? null)) {
            $payload = PayloadCaster::toNullableString($this->rawData['button']['payload'] ?? null);
            if ($payload !== null) {
                return $payload;
            }
        }

        if (is_array($this->rawData['interactive'] ?? null)) {
            $reply = $this->rawData['interactive']['button_reply'] ?? $this->rawData['interactive']['list_reply'] ?? null;
            if (is_array($reply)) {
                return PayloadCaster::toNullableString($reply['id'] ?? null);
            }
        }

        return null;
    }

    /**
     * Returns structured delivery failure error objects when `status === failed`.
     *
     * @return list<array<string, mixed>>
     */
    public function getErrors(): array
    {
        if (!is_array($this->rawData['errors'] ?? null)) {
            return [];
        }

        $errors = [];
        foreach ($this->rawData['errors'] as $error) {
            if (is_array($error)) {
                /** @var array<string, mixed> $error */
                $errors[] = $error;
            }
        }

        return $errors;
    }

    private static function parseTimestamp(mixed $raw): ?DateTimeImmutable
    {
        $ts = PayloadCaster::toNullableInt($raw);
        if ($ts === null || $ts < 0 || $ts > self::MAX_UNIX_TIMESTAMP) {
            return null;
        }

        try {
            return new DateTimeImmutable('@' . $ts);
        } catch (Exception) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function detectKind(array $data): string
    {
        $status = is_string($data['status'] ?? null) ? strtolower(trim($data['status'])) : '';
        if ($status === WhatsAppMessageStatus::RECEIVED->value) {
            return self::KIND_INBOUND;
        }
        if ($status !== '') {
            return self::KIND_STATUS;
        }

        if (PayloadCaster::toNullableString($data['from_user_id'] ?? null, trim: true) !== null) {
            return self::KIND_INBOUND;
        }

        $hasOutboundRecipient = PayloadCaster::toNullableString($data['to'] ?? null, trim: true) !== null
            || PayloadCaster::toNullableString($data['recipient_id'] ?? null, trim: true) !== null
            || PayloadCaster::toNullableString($data['recipient_user_id'] ?? null, trim: true) !== null;

        if (!$hasOutboundRecipient && self::hasInboundPayloadField($data)) {
            return self::KIND_INBOUND;
        }

        return self::KIND_SENT;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function hasInboundPayloadField(array $data): bool
    {
        foreach (self::INBOUND_PAYLOAD_KEYS as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $value = $data[$key];
            if (is_array($value) && $value !== []) {
                return true;
            }
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }
}
