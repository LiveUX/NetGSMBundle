<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Bridge\Notifier;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Sms\Request\SendSmsRequest;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;

/**
 * Per-message options passed to Symfony Notifier's `SmsMessage` when targeting {@see NetgsmTransport}.
 *
 * Leave `$otp` as `null` to inherit the transport DSN's `?otp=0|1` default, or explicitly set
 * `true`/`false` to override routing per message.
 */
final readonly class NetgsmOptions implements MessageOptionsInterface
{
    public ?DateTimeImmutable $startAt;

    public ?DateTimeImmutable $stopAt;

    public function __construct(
        public ?string $sender = null,
        public ?SmsEncoding $encoding = null,
        public ?IysFilter $iysFilter = null,
        public ?bool $otp = null,
        public ?bool $enterpriseOtp = null,
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        public ?string $referenceId = null,
        public ?string $partnerCode = null,
        public ?string $appName = null,
    ) {
        SendSmsRequest::assertOptionalFieldLimits($partnerCode, $referenceId, $appName, 'NetgsmOptions');

        $this->startAt = $startAt !== null ? DateTimeImmutable::createFromInterface($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeImmutable::createFromInterface($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && $this->stopAt < $this->startAt) {
            throw new ConfigurationException('NetgsmOptions stopAt cannot be earlier than startAt.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $options = [];

        if ($this->otp !== null) {
            $options['otp'] = $this->otp;
        }
        if ($this->sender !== null) {
            $options['sender'] = $this->sender;
        }
        if ($this->encoding !== null) {
            $options['encoding'] = $this->encoding->value;
        }
        if ($this->iysFilter !== null) {
            $options['iys_filter'] = $this->iysFilter->value;
        }
        if ($this->enterpriseOtp !== null) {
            $options['enterprise_otp'] = $this->enterpriseOtp;
        }
        if ($this->startAt !== null) {
            $options['start_at'] = DateTimeFormatter::formatIso8601($this->startAt);
        }
        if ($this->stopAt !== null) {
            $options['stop_at'] = DateTimeFormatter::formatIso8601($this->stopAt);
        }
        if ($this->referenceId !== null) {
            $options['reference_id'] = $this->referenceId;
        }
        if ($this->partnerCode !== null) {
            $options['partner_code'] = $this->partnerCode;
        }
        if ($this->appName !== null) {
            $options['app_name'] = $this->appName;
        }

        return $options;
    }

    public function getRecipientId(): ?string
    {
        return null;
    }
}
