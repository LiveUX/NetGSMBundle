<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;

/**
 * Query parameters for `GET /stats` (aggregated per-outcome statistics for a single job).
 */
final readonly class StatsQuery
{
    public string $jobId;

    public ?string $month;

    /**
     * @param string      $jobId Target job identifier
     * @param string|null $month Optional billing month in `YYYY-MM` format (e.g. `2026-09`)
     */
    public function __construct(
        string $jobId,
        ?string $month = null,
    ) {
        $trimmedJobId = trim($jobId);
        if ($trimmedJobId === '') {
            throw new ConfigurationException('StatsQuery jobId cannot be empty.');
        }

        $trimmedMonth = $month !== null ? trim($month) : '';
        if ($trimmedMonth !== '' && preg_match('/^\d{4}-(0[1-9]|1[0-2])\z/', $trimmedMonth) !== 1) {
            throw new ConfigurationException(sprintf('StatsQuery month "%s" must use YYYY-MM format (e.g. 2026-09).', $month));
        }

        $this->jobId = $trimmedJobId;
        $this->month = $trimmedMonth !== '' ? $trimmedMonth : null;
    }

    /**
     * @return array<string, string>
     */
    public function toQueryArray(): array
    {
        $query = ['jobId' => $this->jobId];

        if ($this->month !== null) {
            $query['month'] = $this->month;
        }

        return $query;
    }
}
