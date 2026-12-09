<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Enum\DeliveryStatus;
use LiveUX\NetgsmBundle\Enum\FailReason;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Single aggregated outcome row returned by `GET /stats`.
 */
final readonly class StatEntry
{
    public function __construct(
        public ?DeliveryStatus $status,
        public ?FailReason $failReason,
        public ?int $messageCount,
        public ?int $totalParts,
        public bool $domestic,
        public ?string $charging,
        public ?string $chargeDescription,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            status: is_string($data['status'] ?? null) ? DeliveryStatus::tryFrom($data['status']) : null,
            failReason: is_string($data['failReason'] ?? null) ? FailReason::tryFrom($data['failReason']) : null,
            messageCount: PayloadCaster::toNullableInt($data['messageCount'] ?? null),
            totalParts: PayloadCaster::toNullableInt($data['totalParts'] ?? null),
            domestic: PayloadCaster::toBool($data['domestic'] ?? null, true),
            charging: PayloadCaster::toNullableString($data['charging'] ?? null),
            chargeDescription: PayloadCaster::toNullableString($data['chargeDescription'] ?? null),
        );
    }
}
