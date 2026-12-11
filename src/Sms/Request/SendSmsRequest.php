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
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Request payload for `POST /send` (single or bulk SMS up to 1,000,000 messages per job).
 */
final readonly class SendSmsRequest
{
    public const int MAX_REFERENCE_ID_LENGTH = 50;
    private const int MAX_MESSAGES = 1_000_000;

    /** @var list<SmsMessageItem> */
    public array $messages;

    public ?DateTimeImmutable $startAt;

    public ?DateTimeImmutable $stopAt;

    /**
     * @param list<SmsMessageItem>   $messages    One or more recipient/text pairs (max 1,000,000)
     * @param string|null            $sender      Approved sender header (falls back to account `default_sender`)
     * @param SmsEncoding|null       $encoding    Character encoding (falls back to account `default_encoding`)
     * @param IysFilter|null         $iysFilter   IYS commercial consent filter (falls back to account `default_iys_filter`)
     * @param DateTimeInterface|null $startAt     Optional future scheduled dispatch timestamp (ISO-8601)
     * @param DateTimeInterface|null $stopAt      Optional delivery deadline timestamp (ISO-8601)
     * @param string|null            $partnerCode Optional partner code (max 32 chars)
     * @param string|null            $referenceId Optional caller correlation ID echoed in delivery reports (max 50 chars)
     * @param string|null            $appName     Optional application name metadata (max 50 chars)
     */
    public function __construct(
        array $messages,
        public ?string $sender = null,
        public ?SmsEncoding $encoding = null,
        public ?IysFilter $iysFilter = null,
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        public ?string $partnerCode = null,
        public ?string $referenceId = null,
        public ?string $appName = null,
    ) {
        if ($messages === []) {
            throw new ConfigurationException('SendSmsRequest requires at least one SmsMessageItem.');
        }
        if (count($messages) > self::MAX_MESSAGES) {
            throw new ConfigurationException(sprintf('SendSmsRequest accepts at most %d messages per job.', self::MAX_MESSAGES));
        }

        $normalizedMessages = array_is_list($messages) ? $messages : array_values($messages);
        foreach ($normalizedMessages as $item) {
            /* @phpstan-ignore instanceof.alwaysTrue */
            if (!$item instanceof SmsMessageItem) {
                throw new ConfigurationException('SendSmsRequest messages must contain only SmsMessageItem instances.');
            }
        }

        self::assertOptionalFieldLimits($partnerCode, $referenceId, $appName, 'SendSmsRequest');

        $this->messages = $normalizedMessages;
        $this->startAt = $startAt !== null ? DateTimeImmutable::createFromInterface($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeImmutable::createFromInterface($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && $this->stopAt < $this->startAt) {
            throw new ConfigurationException('SendSmsRequest stopAt cannot be earlier than startAt.');
        }
    }

    /**
     * Serializes the request to a Netgsm SMS API v3 JSON array applying account defaults where omitted.
     *
     * @return array<string, mixed>
     *
     * @throws ConfigurationException when no sender header is supplied or configured on the account
     */
    public function toArray(AccountConfig $account): array
    {
        $sender = PayloadCaster::toTrimmedStringOrNull($this->sender) ?? $account->defaultSender;
        if ($sender === null) {
            throw new ConfigurationException(sprintf('No sender header provided for POST /send and account "%s" has no default_sender configured.', $account->name));
        }

        $serializedMessages = [];
        foreach ($this->messages as $item) {
            $serializedMessages[] = $item->toArray();
        }

        $payload = [
            'sender' => $sender,
            'messages' => $serializedMessages,
            'encoding' => ($this->encoding ?? $account->defaultEncoding)->value,
            'iysFilter' => ($this->iysFilter ?? $account->defaultIysFilter)->value,
        ];

        if ($this->startAt !== null) {
            $payload['startAt'] = DateTimeFormatter::formatIso8601($this->startAt);
        }
        if ($this->stopAt !== null) {
            $payload['stopAt'] = DateTimeFormatter::formatIso8601($this->stopAt);
        }

        $partnerCode = PayloadCaster::toTrimmedStringOrNull($this->partnerCode) ?? $account->partnerCode;
        if ($partnerCode !== null) {
            $payload['partnerCode'] = $partnerCode;
        }

        $referenceId = PayloadCaster::toTrimmedStringOrNull($this->referenceId);
        if ($referenceId !== null) {
            $payload['referenceId'] = $referenceId;
        }

        $appName = PayloadCaster::toTrimmedStringOrNull($this->appName) ?? $account->appName;
        if ($appName !== null) {
            $payload['appName'] = $appName;
        }

        return $payload;
    }

    /**
     * @internal
     */
    public static function assertOptionalFieldLimits(
        ?string $partnerCode,
        ?string $referenceId,
        ?string $appName,
        string $className,
    ): void {
        $trimmedPartner = PayloadCaster::toTrimmedStringOrNull($partnerCode);
        if ($trimmedPartner !== null && mb_strlen($trimmedPartner, 'UTF-8') > AccountConfig::MAX_PARTNER_CODE_LENGTH) {
            throw new ConfigurationException(sprintf('%s partnerCode cannot exceed %d characters.', $className, AccountConfig::MAX_PARTNER_CODE_LENGTH));
        }

        $trimmedRef = PayloadCaster::toTrimmedStringOrNull($referenceId);
        if ($trimmedRef !== null && mb_strlen($trimmedRef, 'UTF-8') > self::MAX_REFERENCE_ID_LENGTH) {
            throw new ConfigurationException(sprintf('%s referenceId cannot exceed %d characters.', $className, self::MAX_REFERENCE_ID_LENGTH));
        }

        $trimmedApp = PayloadCaster::toTrimmedStringOrNull($appName);
        if ($trimmedApp !== null && mb_strlen($trimmedApp, 'UTF-8') > AccountConfig::MAX_APP_NAME_LENGTH) {
            throw new ConfigurationException(sprintf('%s appName cannot exceed %d characters.', $className, AccountConfig::MAX_APP_NAME_LENGTH));
        }
    }
}
