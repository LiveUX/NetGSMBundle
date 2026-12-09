<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Single inbound SMS record returned by `GET /inbox`.
 */
final readonly class InboxMessage
{
    public function __construct(
        public ?string $id,
        public ?string $jobId,
        public ?string $sender,
        public ?string $text,
        public ?string $operator,
        public ?DateTimeImmutable $receivedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: PayloadCaster::toNullableString($data['id'] ?? null),
            jobId: PayloadCaster::toNullableString($data['jobId'] ?? null),
            sender: PayloadCaster::toNullableString($data['sender'] ?? null),
            text: is_string($data['text'] ?? null) ? $data['text'] : PayloadCaster::toNullableString($data['text'] ?? null),
            operator: PayloadCaster::toNullableString($data['operator'] ?? null),
            receivedAt: DateTimeFormatter::parseNullableIso8601($data['receivedAt'] ?? null),
        );
    }
}
