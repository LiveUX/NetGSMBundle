<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;

/**
 * Query parameters for `GET /report` (paginated delivery report lookup).
 */
final readonly class ReportQuery
{
    /** @var list<string> */
    public array $jobIds;

    public ?DateTimeImmutable $startAt;

    public ?DateTimeImmutable $stopAt;

    public int $page;

    /**
     * @param list<string>           $jobIds  Optional list of job IDs to filter by
     * @param DateTimeInterface|null $startAt Start of reporting window (must be paired with `$stopAt`, max 1-month span)
     * @param DateTimeInterface|null $stopAt  End of reporting window (must be paired with `$startAt`)
     * @param int                    $page    Zero-based page index
     */
    public function __construct(
        array $jobIds = [],
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        int $page = 0,
    ) {
        if (($startAt === null) !== ($stopAt === null)) {
            throw new ConfigurationException('ReportQuery requires both startAt and stopAt when filtering by date range.');
        }

        $normalizedJobIds = [];
        foreach (array_values($jobIds) as $jobId) {
            $trimmedJobId = trim($jobId);
            if ($trimmedJobId === '') {
                throw new ConfigurationException('ReportQuery jobIds cannot contain empty values.');
            }
            $normalizedJobIds[] = $trimmedJobId;
        }

        $this->jobIds = $normalizedJobIds;
        $this->startAt = $startAt !== null ? DateTimeImmutable::createFromInterface($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeImmutable::createFromInterface($stopAt) : null;
        $this->page = max(0, $page);

        if ($this->startAt !== null && $this->stopAt !== null && $this->stopAt < $this->startAt) {
            throw new ConfigurationException('ReportQuery stopAt cannot be earlier than startAt.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toQueryArray(): array
    {
        $query = ['page' => $this->page];

        if ($this->jobIds !== []) {
            $query['jobIds'] = $this->jobIds;
        }
        if ($this->startAt !== null) {
            $query['startAt'] = DateTimeFormatter::formatIso8601($this->startAt);
        }
        if ($this->stopAt !== null) {
            $query['stopAt'] = DateTimeFormatter::formatIso8601($this->stopAt);
        }

        return $query;
    }
}
