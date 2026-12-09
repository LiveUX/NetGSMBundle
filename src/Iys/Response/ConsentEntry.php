<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Response;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentSource;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentStatus;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Single recipient consent record returned by `GET /iys/v1/consents`.
 */
final readonly class ConsentEntry
{
    public function __construct(
        public ?ConsentType $type,
        public ?ConsentSource $source,
        public string $recipient,
        public ?ConsentStatus $status,
        public ?DateTimeImmutable $consentDate,
        public ?RecipientType $recipientType,
        public ?DateTimeImmutable $creationDate,
        public ?string $queryStatus,
        public ?int $retailerAccessCount,
        public int $errorCode,
        public ?string $message,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            type: is_string($data['type'] ?? null) ? ConsentType::tryFrom(strtoupper(trim($data['type']))) : null,
            source: is_string($data['source'] ?? null) ? ConsentSource::tryFrom(strtoupper(trim($data['source']))) : null,
            recipient: PayloadCaster::toString($data['recipient'] ?? null),
            status: is_string($data['status'] ?? null) ? ConsentStatus::tryFrom(strtoupper(trim($data['status']))) : null,
            consentDate: DateTimeFormatter::parseWebhookDateTime($data['consentDate'] ?? null),
            recipientType: is_string($data['recipientType'] ?? null) ? RecipientType::tryFrom(strtoupper(trim($data['recipientType']))) : null,
            creationDate: DateTimeFormatter::parseWebhookDateTime($data['creationDate'] ?? null),
            queryStatus: PayloadCaster::toNullableString($data['queryStatus'] ?? null),
            retailerAccessCount: PayloadCaster::toNullableInt($data['retailerAccessCount'] ?? null),
            errorCode: PayloadCaster::toInt($data['errorCode'] ?? null),
            message: PayloadCaster::toNullableString($data['message'] ?? null),
        );
    }

    public function isFound(): bool
    {
        return $this->errorCode === 0 && $this->status !== null;
    }

    public function isApproved(): bool
    {
        return $this->isFound() && $this->status === ConsentStatus::ONAY;
    }
}
