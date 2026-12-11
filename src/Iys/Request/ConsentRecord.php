<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Request;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentSource;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentStatus;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;

/**
 * Single consent record submitted to `POST /iys/v1/consents`.
 */
final readonly class ConsentRecord
{
    public string $recipient;

    public DateTimeImmutable|string $consentDate;

    /** @var list<int>|null */
    public ?array $retailerAccess;

    /**
     * @param list<int>|null $retailerAccess
     */
    public function __construct(
        string $recipient,
        public RecipientType $recipientType,
        public ConsentType $type,
        public ConsentSource $source,
        public ConsentStatus $status,
        DateTimeInterface|string $consentDate,
        public ?int $retailerCode = null,
        ?array $retailerAccess = null,
    ) {
        $trimmedRecipient = trim($recipient);
        if ($trimmedRecipient === '') {
            throw new ConfigurationException('ConsentRecord recipient cannot be empty.');
        }

        if ($retailerCode !== null && $retailerCode < 0) {
            throw new ConfigurationException('ConsentRecord retailerCode must be a non-negative integer.');
        }

        $normalizedRetailerAccess = null;
        if ($retailerAccess !== null) {
            if ($retailerAccess === []) {
                throw new ConfigurationException('ConsentRecord retailerAccess cannot be an empty array when specified.');
            }
            $normalizedRetailerAccess = array_is_list($retailerAccess) ? $retailerAccess : array_values($retailerAccess);
            foreach ($normalizedRetailerAccess as $code) {
                /* @phpstan-ignore function.alreadyNarrowedType */
                if (!is_int($code) || $code < 0) {
                    throw new ConfigurationException('ConsentRecord retailerAccess must contain only non-negative integers.');
                }
            }
        }

        if ($consentDate instanceof DateTimeInterface) {
            $this->consentDate = DateTimeFormatter::toTurkeyTime($consentDate);
        } else {
            $trimmedDate = trim($consentDate);
            if ($trimmedDate === '') {
                throw new ConfigurationException('ConsentRecord consentDate cannot be empty.');
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $trimmedDate, DateTimeFormatter::turkeyTimeZone());
            $errors = DateTimeImmutable::getLastErrors();
            if (!$parsed instanceof DateTimeImmutable || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                throw new ConfigurationException(sprintf('ConsentRecord consentDate "%s" must match "Y-m-d H:i:s" format.', $consentDate));
            }
            $this->consentDate = $parsed->format('Y-m-d H:i:s');
        }

        $this->recipient = $trimmedRecipient;
        $this->retailerAccess = $normalizedRetailerAccess;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $dateString = $this->consentDate instanceof DateTimeInterface
            ? $this->consentDate->format('Y-m-d H:i:s')
            : $this->consentDate;

        $data = [
            'recipient' => $this->recipient,
            'recipientType' => $this->recipientType->value,
            'type' => $this->type->value,
            'source' => $this->source->value,
            'status' => $this->status->value,
            'consentDate' => $dateString,
        ];

        if ($this->retailerCode !== null) {
            $data['retailerCode'] = $this->retailerCode;
        }
        if ($this->retailerAccess !== null) {
            $data['retailerAccess'] = $this->retailerAccess;
        }

        return $data;
    }
}
