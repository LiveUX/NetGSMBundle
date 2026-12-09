<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Aggregated job delivery statistics returned by `GET /stats`.
 */
final readonly class StatsResponse
{
    /**
     * @param list<StatEntry> $stats
     */
    public function __construct(
        public string $jobId,
        public string $month,
        public int $count,
        public array $stats,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $stats = [];
        if (is_array($data['stats'] ?? null)) {
            foreach ($data['stats'] as $row) {
                if (is_array($row)) {
                    $stats[] = StatEntry::fromArray($row);
                }
            }
        }

        return new self(
            jobId: PayloadCaster::toString($data['jobId'] ?? null),
            month: PayloadCaster::toString($data['month'] ?? null),
            count: PayloadCaster::toInt($data['count'] ?? null, count($stats)),
            stats: $stats,
        );
    }
}
