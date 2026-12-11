<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Paginated message history returned by `POST /messages/list`.
 */
final readonly class WhatsAppMessageListResponse
{
    /**
     * @param list<WhatsAppMessageResponse> $rows
     */
    public function __construct(
        public int $currentPage,
        public int $totalRecords,
        public int $totalPages,
        public array $rows,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        if (is_array($data['data'] ?? null) && !isset($data['rows'])) {
            $data = $data['data'];
        }
        $rows = [];

        if (is_array($data['rows'] ?? null)) {
            foreach ($data['rows'] as $row) {
                if (is_array($row)) {
                    $rows[] = WhatsAppMessageResponse::fromArray($row);
                }
            }
        }

        return new self(
            currentPage: PayloadCaster::toInt($data['current_page'] ?? null, 1),
            totalRecords: PayloadCaster::toInt($data['total_records'] ?? null, count($rows)),
            totalPages: PayloadCaster::toInt($data['total_pages'] ?? null, $rows === [] ? 0 : 1),
            rows: $rows,
        );
    }
}
