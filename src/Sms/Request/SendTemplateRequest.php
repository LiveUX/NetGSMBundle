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

/**
 * Request payload for `POST /send/template` (up to 20 template message entries per call).
 */
final readonly class SendTemplateRequest
{
    private const int MAX_TEMPLATES = 20;

    /** @var list<TemplateMessageItem> */
    public array $templates;

    public ?DateTimeImmutable $startAt;

    public ?DateTimeImmutable $stopAt;

    /**
     * @param list<TemplateMessageItem> $templates
     */
    public function __construct(
        array $templates,
        public ?string $sender = null,
        public ?SmsEncoding $encoding = null,
        public ?IysFilter $iysFilter = null,
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        public ?string $partnerCode = null,
        public ?string $referenceId = null,
        public ?string $appName = null,
    ) {
        $normalizedTemplates = array_values($templates);
        if ($normalizedTemplates === []) {
            throw new ConfigurationException('SendTemplateRequest requires at least one TemplateMessageItem.');
        }
        if (count($normalizedTemplates) > self::MAX_TEMPLATES) {
            throw new ConfigurationException(sprintf('SendTemplateRequest accepts at most %d templates per call.', self::MAX_TEMPLATES));
        }

        foreach ($normalizedTemplates as $item) {
            /* @phpstan-ignore instanceof.alwaysTrue */
            if (!$item instanceof TemplateMessageItem) {
                throw new ConfigurationException('SendTemplateRequest templates must contain only TemplateMessageItem instances.');
            }
        }

        $this->templates = $normalizedTemplates;
        $this->startAt = $startAt !== null ? DateTimeImmutable::createFromInterface($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeImmutable::createFromInterface($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && $this->stopAt < $this->startAt) {
            throw new ConfigurationException('SendTemplateRequest stopAt cannot be earlier than startAt.');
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
            throw new ConfigurationException(sprintf('No sender header provided for POST /send/template and account "%s" has no default_sender configured.', $account->name));
        }

        $payload = [
            'sender' => trim($sender),
            'templates' => array_map(static fn (TemplateMessageItem $item): array => $item->toArray(), $this->templates),
            'encoding' => ($this->encoding ?? $account->defaultEncoding)->value,
            'iysFilter' => ($this->iysFilter ?? $account->defaultIysFilter)->value,
        ];

        if ($this->startAt !== null) {
            $payload['startAt'] = DateTimeFormatter::formatIso8601($this->startAt);
        }
        if ($this->stopAt !== null) {
            $payload['stopAt'] = DateTimeFormatter::formatIso8601($this->stopAt);
        }

        $partnerCode = $this->partnerCode !== null && trim($this->partnerCode) !== '' ? trim($this->partnerCode) : $account->partnerCode;
        if ($partnerCode !== null && trim($partnerCode) !== '') {
            $payload['partnerCode'] = trim($partnerCode);
        }

        if ($this->referenceId !== null && trim($this->referenceId) !== '') {
            $payload['referenceId'] = trim($this->referenceId);
        }

        $appName = $this->appName !== null && trim($this->appName) !== '' ? trim($this->appName) : $account->appName;
        if ($appName !== null && trim($appName) !== '') {
            $payload['appName'] = trim($appName);
        }

        return $payload;
    }
}
