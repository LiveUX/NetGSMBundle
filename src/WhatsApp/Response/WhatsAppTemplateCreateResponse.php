<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppTemplateCategory;

/**
 * Response returned by `POST /template/create`.
 */
final readonly class WhatsAppTemplateCreateResponse
{
    public function __construct(
        public string $id,
        public string $status,
        public ?WhatsAppTemplateCategory $category,
        public string $rawCategory,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        if (is_array($data['data'] ?? null) && !isset($data['id'])) {
            $data = $data['data'];
        }
        $rawCategory = PayloadCaster::toString($data['category'] ?? null);

        return new self(
            id: PayloadCaster::toString($data['id'] ?? null),
            status: PayloadCaster::toString($data['status'] ?? null),
            category: WhatsAppTemplateCategory::tryFrom(strtoupper(trim($rawCategory))),
            rawCategory: $rawCategory,
        );
    }
}
