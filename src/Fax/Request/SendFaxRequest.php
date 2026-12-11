<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Fax\Request;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;

/**
 * Step-2 fax dispatch request (`POST /fax/send` with `parametre=2`) targeting one or more fax numbers
 * using a previously uploaded `$refId`.
 */
final readonly class SendFaxRequest
{
    public const string REF_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}\z/';
    private const string RECIPIENT_PATTERN = '/^\+?\d{7,16}\z/';

    public string $refId;

    /** @var list<string> */
    public array $recipients;

    public ?DateTimeImmutable $startAt;

    public ?DateTimeImmutable $stopAt;

    /**
     * @param list<string> $recipients One or more recipient fax numbers (e.g. `312XXXXXXX`)
     */
    public function __construct(
        string $refId,
        array $recipients,
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
    ) {
        $trimmedRefId = trim($refId);
        if ($trimmedRefId === '' || preg_match(self::REF_ID_PATTERN, $trimmedRefId) !== 1) {
            throw new ConfigurationException('SendFaxRequest requires a valid refId matching /^[A-Za-z0-9._-]{1,64}$/.');
        }

        $normalizedRecipients = [];
        foreach ($recipients as $recipient) {
            /* @phpstan-ignore function.alreadyNarrowedType */
            if (!is_string($recipient)) {
                throw new ConfigurationException('SendFaxRequest recipients must contain only strings.');
            }
            $trimmedRecipient = trim($recipient);
            if ($trimmedRecipient === '' || preg_match(self::RECIPIENT_PATTERN, $trimmedRecipient) !== 1) {
                throw new ConfigurationException('SendFaxRequest recipients must be valid fax phone numbers (7-16 digits, optional leading "+") without commas or control characters.');
            }
            $normalizedRecipients[] = $trimmedRecipient;
        }
        if ($normalizedRecipients === []) {
            throw new ConfigurationException('SendFaxRequest requires at least one recipient fax number.');
        }

        if (($startAt === null) !== ($stopAt === null)) {
            throw new ConfigurationException('SendFaxRequest requires both startAt and stopAt when scheduling a fax window.');
        }

        $this->refId = $trimmedRefId;
        $this->recipients = $normalizedRecipients;
        $this->startAt = $startAt !== null ? DateTimeFormatter::toTurkeyTime($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeFormatter::toTurkeyTime($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && ($this->stopAt <= $this->startAt || $this->stopAt->format('YmdHi') <= $this->startAt->format('YmdHi'))) {
            throw new ConfigurationException('SendFaxRequest stopAt must be at least 1 minute later than startAt (Netgsm Fax evaluates schedules at minute precision).');
        }
    }
}
