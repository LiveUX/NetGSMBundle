<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Enum\RejectionReason;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Describes a single rejected message item returned in `SmsSendResponse.rejectedItems`
 * or in `NO_DELIVERABLE_MESSAGES` error payloads.
 */
final readonly class RejectedMessage
{
    public function __construct(
        public int $index,
        public ?string $recipient,
        public ?RejectionReason $reason,
        public string $rawReason,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawReason = PayloadCaster::toString($data['reason'] ?? null);

        return new self(
            index: PayloadCaster::toInt($data['index'] ?? null),
            recipient: PayloadCaster::toNullableString($data['recipient'] ?? null),
            reason: RejectionReason::tryFrom($rawReason),
            rawReason: $rawReason,
        );
    }
}
