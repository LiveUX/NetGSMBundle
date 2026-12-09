<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook\Payload;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentSource;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentStatus;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Single consent result or citizen-initiated consent change item inside a Netgsm IYS webhook batch.
 *
 * Note: Citizen-initiated changes originating directly from IYS channels (`IYS_3338`, `IYS_CM`,
 * `IYS_WEB`, `IYS_MOBIL`, `IYS_KISA_LINK`) populate `$rawSource` while `$source` is `null`
 * because {@see ConsentSource} models `HS_*` service-provider submission sources.
 */
final readonly class IysWebhookEntry
{
    /**
     * @param list<int>            $retailerAccess
     * @param array<string, mixed> $rawData
     */
    public function __construct(
        public ?int $iysCode,
        public ?int $brandCode,
        public string $submitId,
        public string $resultStatus,
        public string $errorCode,
        public string $errorMessage,
        public ?DateTimeImmutable $createdAt,
        public string $rawCreationDate,
        public string $userRefCode,
        public ?string $transactionId,
        public ?ConsentType $type,
        public ?string $rawType,
        public ?ConsentSource $source,
        public ?string $rawSource,
        public string $recipient,
        public ?ConsentStatus $status,
        public ?string $rawStatus,
        public ?DateTimeImmutable $consentAt,
        public string $rawConsentDate,
        public ?RecipientType $recipientType,
        public ?string $rawRecipientType,
        public ?int $retailerCode,
        public array $retailerAccess,
        public array $rawData,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawCreationDate = PayloadCaster::toString($data['creationdate'] ?? $data['creationDate'] ?? null);
        $rawConsentDate = PayloadCaster::toString($data['consentDate'] ?? $data['consentdate'] ?? null);
        $rawType = PayloadCaster::toNullableString($data['type'] ?? null, trim: true);
        $rawSource = PayloadCaster::toNullableString($data['source'] ?? null, trim: true);
        $rawStatus = PayloadCaster::toNullableString($data['status'] ?? null, trim: true);
        $rawRecipientType = PayloadCaster::toNullableString($data['recipientType'] ?? $data['recipienttype'] ?? null, trim: true);

        return new self(
            iysCode: PayloadCaster::toNullableInt($data['iyscode'] ?? $data['iysCode'] ?? null),
            brandCode: PayloadCaster::toNullableInt($data['brandcode'] ?? $data['brandCode'] ?? null),
            submitId: PayloadCaster::toString($data['submitid'] ?? $data['submitId'] ?? null),
            resultStatus: PayloadCaster::toString($data['resultstatus'] ?? $data['resultStatus'] ?? null),
            errorCode: PayloadCaster::toString($data['errcode'] ?? $data['errCode'] ?? null),
            errorMessage: PayloadCaster::toString($data['errmsg'] ?? $data['errMsg'] ?? null),
            createdAt: DateTimeFormatter::parseWebhookDateTime($rawCreationDate),
            rawCreationDate: $rawCreationDate,
            userRefCode: PayloadCaster::toString($data['user_refcode'] ?? $data['userRefCode'] ?? null),
            transactionId: PayloadCaster::toNullableString($data['transactionid'] ?? $data['transactionId'] ?? null, trim: true),
            type: $rawType !== null ? ConsentType::tryFrom(strtoupper($rawType)) : null,
            rawType: $rawType,
            source: $rawSource !== null ? ConsentSource::tryFrom(strtoupper($rawSource)) : null,
            rawSource: $rawSource,
            recipient: PayloadCaster::toString($data['recipient'] ?? null),
            status: $rawStatus !== null ? ConsentStatus::tryFrom(strtoupper($rawStatus)) : null,
            rawStatus: $rawStatus,
            consentAt: DateTimeFormatter::parseWebhookDateTime($rawConsentDate),
            rawConsentDate: $rawConsentDate,
            recipientType: $rawRecipientType !== null ? RecipientType::tryFrom(strtoupper($rawRecipientType)) : null,
            rawRecipientType: $rawRecipientType,
            retailerCode: PayloadCaster::toNullableInt($data['retailerCode'] ?? $data['retailercode'] ?? null),
            retailerAccess: self::parseRetailerAccess($data['retailerAccess'] ?? $data['retaileraccess'] ?? null),
            rawData: $data,
        );
    }

    public function isSuccess(): bool
    {
        return strtolower(trim($this->resultStatus)) === 'success' && $this->errorCode === '';
    }

    public function isCitizenInitiated(): bool
    {
        return $this->rawSource !== null && str_starts_with(strtoupper($this->rawSource), 'IYS_');
    }

    /**
     * Parses Netgsm IYS `retailerAccess` represented either as a JSON list (`[123456, 789456]`)
     * or Netgsm's documented brace-delimited string (`"{123456,789456}"`).
     *
     * @return list<int>
     */
    private static function parseRetailerAccess(mixed $raw): array
    {
        if (is_array($raw)) {
            $codes = [];
            foreach ($raw as $item) {
                $parsed = PayloadCaster::toNullableInt($item);
                if ($parsed !== null && $parsed >= 0) {
                    $codes[] = $parsed;
                }
            }

            return $codes;
        }

        if (!is_string($raw)) {
            return [];
        }

        $stripped = trim($raw, " \t\n\r\0\x0B{}[]");
        if ($stripped === '') {
            return [];
        }

        $codes = [];
        foreach (explode(',', $stripped) as $part) {
            $parsed = PayloadCaster::toNullableInt(trim($part));
            if ($parsed !== null && $parsed >= 0) {
                $codes[] = $parsed;
            }
        }

        return $codes;
    }
}
