<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook\Payload;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Enum\DeliveryStatus;
use LiveUX\NetgsmBundle\Enum\FailReason;
use LiveUX\NetgsmBundle\Enum\Operator;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Strongly typed representation of one recipient row in Netgsm's delivery report webhook payload.
 *
 * Automatically translates Netgsm's numeric webhook codes (`status`, `operator`, `errorCode`)
 * into the same typed enums returned by `GET /report`.
 */
final readonly class DeliveryReportWebhookEntry
{
    public function __construct(
        public string $jobId,
        public string $number,
        public int $rawStatus,
        public DeliveryStatus $status,
        public int $rawOperator,
        public Operator $operator,
        public int $messageLength,
        public ?DateTimeImmutable $deliveredAt,
        public ?int $rawErrorCode,
        public ?FailReason $failReason,
        public ?string $referenceId,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawStatus = PayloadCaster::toInt($data['status'] ?? null, 0);
        $rawOperator = PayloadCaster::toInt($data['operator'] ?? null, 0);
        $rawErrorCode = PayloadCaster::toNullableInt($data['errorCode'] ?? null);

        return new self(
            jobId: PayloadCaster::toString($data['jobid'] ?? null),
            number: PayloadCaster::toString($data['number'] ?? null),
            rawStatus: $rawStatus,
            status: DeliveryStatus::fromWebhookCode($rawStatus),
            rawOperator: $rawOperator,
            operator: Operator::fromWebhookCode($rawOperator),
            messageLength: PayloadCaster::toInt($data['msglen'] ?? null, 0),
            deliveredAt: DateTimeFormatter::parseWebhookDateTime($data['deliveredDate'] ?? null),
            rawErrorCode: $rawErrorCode,
            failReason: FailReason::fromWebhookStatusAndError($rawStatus, $rawErrorCode),
            referenceId: PayloadCaster::toNullableString($data['referansID'] ?? null),
        );
    }

    public function isDelivered(): bool
    {
        return $this->status === DeliveryStatus::DELIVERED;
    }
}
