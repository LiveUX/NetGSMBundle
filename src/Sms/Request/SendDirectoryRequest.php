<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PhoneNumberNormalizer;

/**
 * Request payload for `POST /directory/send` (sending a single message to address-book groups and/or contacts).
 *
 * Note: Per Netgsm SMS API v3, `/directory/send` only accepts `DEFAULT` or `TURKISH` encoding (not `UNICODE`).
 */
final readonly class SendDirectoryRequest
{
    /** @var list<int> */
    public array $groupIds;

    /** @var list<DirectoryContact> */
    public array $contacts;

    /** @var list<string> */
    public array $recipients;

    public ?DateTimeImmutable $startAt;

    public ?DateTimeImmutable $stopAt;

    /**
     * @param list<int>              $groupIds            Netgsm portal directory group IDs
     * @param list<DirectoryContact> $contacts            Inline contact records with optional name/surname/address
     * @param list<string>           $recipients          Additional raw phone numbers
     * @param bool                   $normalizeRecipients Set to false to preserve raw recipient format
     */
    public function __construct(
        public string $text,
        public ?string $sender = null,
        public ?SmsEncoding $encoding = null,
        public ?IysFilter $iysFilter = null,
        array $groupIds = [],
        array $contacts = [],
        array $recipients = [],
        public ?string $address1 = null,
        public ?string $address2 = null,
        public ?int $addressType = null,
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        public bool $normalizeRecipients = true,
    ) {
        if (trim($text) === '') {
            throw new ConfigurationException('SendDirectoryRequest text cannot be empty.');
        }

        if ($encoding === SmsEncoding::UNICODE) {
            throw new ConfigurationException('Netgsm POST /directory/send does not support UNICODE encoding; use DEFAULT or TURKISH.');
        }

        if ($addressType !== null && ($addressType < 0 || $addressType > 17)) {
            throw new ConfigurationException('SendDirectoryRequest addressType must be between 0 and 17.');
        }

        $normalizedGroupIds = array_values($groupIds);
        foreach ($normalizedGroupIds as $groupId) {
            if ($groupId <= 0) {
                throw new ConfigurationException('SendDirectoryRequest groupIds must contain only positive integers.');
            }
        }
        $normalizedContacts = array_values($contacts);
        $normalizedRecipients = [];
        foreach (array_values($recipients) as $phone) {
            if ($normalizeRecipients) {
                $normalizedRecipients[] = PhoneNumberNormalizer::toSmsRecipient($phone);
            } else {
                $trimmedPhone = trim($phone);
                if ($trimmedPhone === '') {
                    throw new ConfigurationException('SendDirectoryRequest recipients cannot contain empty phone numbers.');
                }
                $normalizedRecipients[] = $trimmedPhone;
            }
        }

        if ($normalizedGroupIds === [] && $normalizedContacts === []) {
            throw new ConfigurationException('SendDirectoryRequest requires at least one groupId or contact (recipients may only be combined with groupIds or contacts; use SendSmsRequest for raw numbers alone).');
        }

        $this->groupIds = $normalizedGroupIds;
        $this->contacts = $normalizedContacts;
        $this->recipients = $normalizedRecipients;
        $this->startAt = $startAt !== null ? DateTimeImmutable::createFromInterface($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeImmutable::createFromInterface($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && $this->stopAt < $this->startAt) {
            throw new ConfigurationException('SendDirectoryRequest stopAt cannot be earlier than startAt.');
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConfigurationException when no sender header is supplied or configured on the account
     */
    public function toArray(AccountConfig $account): array
    {
        $sender = $this->sender !== null && trim($this->sender) !== '' ? trim($this->sender) : $account->defaultSender;
        if ($sender === null || trim($sender) === '') {
            throw new ConfigurationException(sprintf('No sender header provided for POST /directory/send and account "%s" has no default_sender configured.', $account->name));
        }

        // Only gracefully downgrade when UNICODE was inherited from account default_encoding; explicit UNICODE is rejected in __construct.
        $encoding = $this->encoding ?? $account->defaultEncoding;
        if ($encoding === SmsEncoding::UNICODE) {
            $encoding = SmsEncoding::TURKISH;
        }

        $payload = [
            'sender' => trim($sender),
            'text' => $this->text,
            'encoding' => $encoding->value,
            'iysFilter' => ($this->iysFilter ?? $account->defaultIysFilter)->value,
        ];

        if ($this->groupIds !== []) {
            $payload['groupIds'] = $this->groupIds;
        }
        if ($this->contacts !== []) {
            $payload['contacts'] = array_map(static fn (DirectoryContact $c): array => $c->toArray(), $this->contacts);
        }
        if ($this->recipients !== []) {
            $payload['recipients'] = $this->recipients;
        }
        if ($this->address1 !== null && trim($this->address1) !== '') {
            $payload['address1'] = trim($this->address1);
        }
        if ($this->address2 !== null && trim($this->address2) !== '') {
            $payload['address2'] = trim($this->address2);
        }
        if ($this->addressType !== null) {
            $payload['addressType'] = $this->addressType;
        }
        if ($this->startAt !== null) {
            $payload['startAt'] = DateTimeFormatter::formatIso8601($this->startAt);
        }
        if ($this->stopAt !== null) {
            $payload['stopAt'] = DateTimeFormatter::formatIso8601($this->stopAt);
        }

        return $payload;
    }
}
