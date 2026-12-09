<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Fax\Response;

use LiveUX\NetgsmBundle\Fax\Enum\FaxStatus;

/**
 * Single fax delivery status row returned by `POST /fax/report`.
 */
final readonly class FaxReportEntry
{
    public function __construct(
        public string $jobId,
        public string $phone,
        public ?FaxStatus $status,
        public int $rawStatus,
        public string $duration,
    ) {
    }
}
