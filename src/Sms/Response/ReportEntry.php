<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Enum\DeliveryStatus;
use LiveUX\NetgsmBundle\Enum\FailReason;
use LiveUX\NetgsmBundle\Enum\Operator;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Single recipient delivery report row returned by `GET /report`.
 */
final readonly class ReportEntry
{
    public function __construct(
        public ?string $jobId,
        public ?string $number,
        public ?DeliveryStatus $status,
        public ?Operator $operator,
        public ?int $messageLength,
        public ?DateTimeImmutable $deliveredAt,
        public ?FailReason $failReason,
        public ?string $referenceId,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            jobId: PayloadCaster::toNullableString($data['jobId'] ?? null),
            number: PayloadCaster::toNullableString($data['number'] ?? null),
            status: is_string($data['status'] ?? null) ? DeliveryStatus::tryFrom($data['status']) : null,
            operator: is_string($data['operator'] ?? null) ? Operator::tryFrom($data['operator']) : null,
            messageLength: PayloadCaster::toNullableInt($data['messageLength'] ?? null),
            deliveredAt: DateTimeFormatter::parseNullableIso8601($data['deliveredAt'] ?? null),
            failReason: is_string($data['failReason'] ?? null) ? FailReason::tryFrom($data['failReason']) : null,
            referenceId: PayloadCaster::toNullableString($data['referenceId'] ?? null),
        );
    }

    public function isDelivered(): bool
    {
        return $this->status === DeliveryStatus::DELIVERED;
    }
}
