<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Fax\Request;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Fax\Enum\FaxStatus;
use LiveUX\NetgsmBundle\Util\LegacyResponseParser;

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
        [$this->bulkIds, $this->startAt, $this->stopAt] = LegacyResponseParser::validateReportWindow(
            $bulkIds,
            $startAt,
            $stopAt,
            'FaxReportQuery',
        );
    }
}
