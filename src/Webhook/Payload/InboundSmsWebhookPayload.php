<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook\Payload;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Parsed body of a Netgsm SMS v3 inbound SMS webhook (`POST` callback).
 *
 * Per Netgsm SMS API v3, fields without values are delivered as empty strings (`""`), and
 * the `X-Correlation-Id` request header is sanitized and captured in `$correlationId` when present.
 */
final readonly class InboundSmsWebhookPayload
{
    public function __construct(
        public string $messageId,
        public ?DateTimeImmutable $receivedAt,
        public string $rawMessageDateTime,
        public string $sourceNumber,
        public string $content,
        public string $subscriberNumber,
        public ?string $correlationId = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, ?string $correlationId = null): self
    {
        $rawDateTime = PayloadCaster::toString($data['messageDateTime'] ?? null);
        $normalizedCorrelationId = null;
        if ($correlationId !== null) {
            $cleaned = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', mb_scrub($correlationId, 'UTF-8')));
            if ($cleaned !== '') {
                $normalizedCorrelationId = mb_substr($cleaned, 0, 128, 'UTF-8');
            }
        }

        return new self(
            messageId: PayloadCaster::toString($data['messageId'] ?? null),
            receivedAt: DateTimeFormatter::parseWebhookDateTime($rawDateTime),
            rawMessageDateTime: $rawDateTime,
            sourceNumber: PayloadCaster::toString($data['sourceNumber'] ?? null),
            content: PayloadCaster::toString($data['content'] ?? null),
            subscriberNumber: PayloadCaster::toString($data['subscriberNumber'] ?? null),
            correlationId: $normalizedCorrelationId,
        );
    }
}
