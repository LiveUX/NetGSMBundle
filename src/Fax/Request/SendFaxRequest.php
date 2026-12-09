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
        if ($trimmedRefId === '') {
            throw new ConfigurationException('SendFaxRequest requires a non-empty refId.');
        }

        $normalizedRecipients = [];
        foreach (array_values($recipients) as $recipient) {
            $trimmedRecipient = trim($recipient);
            if ($trimmedRecipient === '' || str_contains($trimmedRecipient, ',') || preg_match('/\s/', $trimmedRecipient) === 1) {
                throw new ConfigurationException('SendFaxRequest recipients cannot be empty or contain commas/whitespace.');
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

        if ($this->startAt !== null && $this->stopAt !== null && $this->stopAt <= $this->startAt) {
            throw new ConfigurationException('SendFaxRequest stopAt must be later than startAt.');
        }
    }
}
