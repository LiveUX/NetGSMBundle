<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Paginated delivery report response returned by `GET /report`.
 */
final readonly class ReportResponse
{
    /**
     * @param list<ReportEntry> $reports
     */
    public function __construct(
        public int $count,
        public int $page,
        public array $reports,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $reports = [];
        if (is_array($data['reports'] ?? null)) {
            foreach ($data['reports'] as $row) {
                if (is_array($row)) {
                    $reports[] = ReportEntry::fromArray($row);
                }
            }
        }

        return new self(
            count: PayloadCaster::toInt($data['count'] ?? null, count($reports)),
            page: PayloadCaster::toInt($data['page'] ?? null),
            reports: $reports,
        );
    }
}
