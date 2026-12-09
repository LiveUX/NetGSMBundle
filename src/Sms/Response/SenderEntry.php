<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Enum\SenderType;
use LiveUX\NetgsmBundle\Enum\SenderUnusableReason;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Registered sender header metadata returned by `GET /senders` and `GET /senders/default`.
 */
final readonly class SenderEntry
{
    public function __construct(
        public ?string $name,
        public SenderType $type,
        public int $brandCode,
        public bool $usable,
        public ?SenderUnusableReason $reason,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: PayloadCaster::toNullableString($data['name'] ?? null),
            type: SenderType::tryFrom(PayloadCaster::toString($data['type'] ?? null)) ?? SenderType::UNKNOWN,
            brandCode: PayloadCaster::toInt($data['brandCode'] ?? null),
            usable: PayloadCaster::toBool($data['usable'] ?? null, false),
            reason: is_string($data['reason'] ?? null) ? SenderUnusableReason::tryFrom($data['reason']) : null,
        );
    }
}
