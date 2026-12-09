<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Paginated template listing returned by `GET /templates`.
 */
final readonly class TemplateListResponse
{
    /**
     * @param list<TemplateEntry> $templates
     */
    public function __construct(
        public int $count,
        public int $page,
        public int $total,
        public int $totalPages,
        public array $templates,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $templates = [];
        if (is_array($data['templates'] ?? null)) {
            foreach ($data['templates'] as $row) {
                if (is_array($row)) {
                    $templates[] = TemplateEntry::fromArray($row);
                }
            }
        }

        return new self(
            count: PayloadCaster::toInt($data['count'] ?? null, count($templates)),
            page: PayloadCaster::toInt($data['page'] ?? null),
            total: PayloadCaster::toInt($data['total'] ?? null, count($templates)),
            totalPages: PayloadCaster::toInt($data['totalPages'] ?? null),
            templates: $templates,
        );
    }
}
