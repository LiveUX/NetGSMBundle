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
        $rawStatus = PayloadCaster::toTrimmedStringOrNull($data['status'] ?? null);
        $rawOperator = PayloadCaster::toTrimmedStringOrNull($data['operator'] ?? null);
        $rawFailReason = PayloadCaster::toTrimmedStringOrNull($data['failReason'] ?? null);

        return new self(
            jobId: PayloadCaster::toNullableString($data['jobId'] ?? null),
            number: PayloadCaster::toNullableString($data['number'] ?? null),
            status: $rawStatus !== null ? DeliveryStatus::tryFrom($rawStatus) : null,
            operator: $rawOperator !== null ? (Operator::tryFrom($rawOperator) ?? Operator::UNKNOWN) : null,
            messageLength: PayloadCaster::toNullableInt($data['messageLength'] ?? null),
            deliveredAt: DateTimeFormatter::parseNullableIso8601($data['deliveredAt'] ?? null),
            failReason: $rawFailReason !== null ? (FailReason::tryFrom($rawFailReason) ?? FailReason::UNKNOWN) : null,
            referenceId: PayloadCaster::toNullableString($data['referenceId'] ?? null),
        );
    }

    public function isDelivered(): bool
    {
        return $this->status === DeliveryStatus::DELIVERED;
    }
}
