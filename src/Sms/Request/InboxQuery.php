<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;

/**
 * Query parameters for `GET /inbox` (reading inbound SMS messages received by the account).
 */
final readonly class InboxQuery
{
    public ?DateTimeImmutable $startAt;

    public ?DateTimeImmutable $stopAt;

    public function __construct(
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
    ) {
        if (($startAt === null) !== ($stopAt === null)) {
            throw new ConfigurationException('InboxQuery requires both startAt and stopAt when filtering by date range.');
        }

        $this->startAt = $startAt !== null ? DateTimeImmutable::createFromInterface($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeImmutable::createFromInterface($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && $this->stopAt < $this->startAt) {
            throw new ConfigurationException('InboxQuery stopAt cannot be earlier than startAt.');
        }
    }

    /**
     * @return array<string, string>
     */
    public function toQueryArray(): array
    {
        $query = [];

        if ($this->startAt !== null) {
            $query['startAt'] = DateTimeFormatter::formatIso8601($this->startAt);
        }
        if ($this->stopAt !== null) {
            $query['stopAt'] = DateTimeFormatter::formatIso8601($this->stopAt);
        }

        return $query;
    }
}
