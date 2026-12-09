<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Landline\Response;

/**
 * Paginated call detail response returned by `POST /voice/report`.
 */
final readonly class CallDetailResponse
{
    /**
     * @param list<CallDetailEntry> $entries
     */
    public function __construct(
        public array $entries,
        public int $totalRecord,
        public int $currentPage,
        public int $perPage,
    ) {
    }
}
