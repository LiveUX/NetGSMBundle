<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Response;

/**
 * Response returned by `GET /template/list`.
 */
final readonly class WhatsAppTemplateListResponse
{
    /**
     * @param list<WhatsAppTemplateEntry> $templates
     */
    public function __construct(
        public array $templates,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $templates = [];
        $rows = $payload['data'] ?? null;
        if (is_array($rows) && !array_is_list($rows) && is_array($rows['data'] ?? null)) {
            $rows = $rows['data'];
        }
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $templates[] = WhatsAppTemplateEntry::fromArray($row);
                }
            }
        }

        return new self(templates: $templates);
    }
}
