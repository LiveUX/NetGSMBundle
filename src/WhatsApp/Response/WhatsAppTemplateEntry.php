<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppTemplateCategory;

/**
 * Single WhatsApp message template returned by `GET /template/list`.
 */
final readonly class WhatsAppTemplateEntry
{
    /**
     * @param list<array<string, mixed>> $components
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $language,
        public ?WhatsAppTemplateCategory $category,
        public string $rawCategory,
        public string $status,
        public ?string $parameterFormat,
        public array $components,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawCategory = PayloadCaster::toString($data['category'] ?? null);
        $components = [];
        if (is_array($data['components'] ?? null)) {
            foreach ($data['components'] as $component) {
                if (is_array($component)) {
                    $components[] = $component;
                }
            }
        }

        return new self(
            id: PayloadCaster::toString($data['id'] ?? null),
            name: PayloadCaster::toString($data['name'] ?? null),
            language: PayloadCaster::toString($data['language'] ?? null),
            category: WhatsAppTemplateCategory::tryFrom(strtoupper(trim($rawCategory))),
            rawCategory: $rawCategory,
            status: PayloadCaster::toString($data['status'] ?? null),
            parameterFormat: PayloadCaster::toNullableString($data['parameter_format'] ?? null),
            components: $components,
        );
    }

    public function isApproved(): bool
    {
        return strtoupper($this->status) === 'APPROVED';
    }
}
