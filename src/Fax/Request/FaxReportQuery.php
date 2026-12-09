<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Fax\Request;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Fax\Enum\FaxStatus;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;

/**
 * Query parameters for `POST /fax/report`.
 */
final readonly class FaxReportQuery
{
    /** @var list<string> */
    public array $bulkIds;

    public ?DateTimeImmutable $startAt;

    public ?DateTimeImmutable $stopAt;

    /**
     * @param array<int|string, string> $bulkIds
     */
    public function __construct(
        array $bulkIds = [],
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        public ?FaxStatus $status = null,
    ) {
        $normalizedBulkIds = [];
        foreach (array_values($bulkIds) as $bulkId) {
            $trimmedBulkId = trim($bulkId);
            if ($trimmedBulkId === '' || str_contains($trimmedBulkId, ',') || preg_match('/\s/', $trimmedBulkId) === 1) {
                throw new ConfigurationException('FaxReportQuery bulkIds cannot be empty or contain commas/whitespace.');
            }
            $normalizedBulkIds[] = $trimmedBulkId;
        }
        if (($startAt === null) !== ($stopAt === null)) {
            throw new ConfigurationException('FaxReportQuery requires both startAt and stopAt when querying by date range.');
        }
        if ($normalizedBulkIds !== [] && $startAt !== null) {
            throw new ConfigurationException('FaxReportQuery cannot combine bulkIds with startAt/stopAt date range filters.');
        }
        if ($normalizedBulkIds === [] && $startAt === null) {
            throw new ConfigurationException('FaxReportQuery requires either at least one bulkId or both startAt and stopAt.');
        }

        $this->bulkIds = $normalizedBulkIds;
        $this->startAt = $startAt !== null ? DateTimeFormatter::toTurkeyTime($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeFormatter::toTurkeyTime($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && $this->stopAt < $this->startAt) {
            throw new ConfigurationException('FaxReportQuery stopAt cannot be earlier than startAt.');
        }
    }
}
