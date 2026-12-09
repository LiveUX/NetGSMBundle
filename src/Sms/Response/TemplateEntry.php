<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Account-owned or public SMS template returned by `GET /templates`.
 */
final readonly class TemplateEntry
{
    /**
     * @param list<TemplateParameter> $parameters
     */
    public function __construct(
        public int $templateId,
        public string $content,
        public string $type,
        public ?string $description,
        public bool $isPublic,
        public array $parameters,
        public ?DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $parameters = [];
        if (is_array($data['parameters'] ?? null)) {
            foreach ($data['parameters'] as $param) {
                if (is_array($param)) {
                    $parameters[] = TemplateParameter::fromArray($param);
                }
            }
        }

        return new self(
            templateId: PayloadCaster::toInt($data['templateId'] ?? null),
            content: PayloadCaster::toString($data['content'] ?? null),
            type: PayloadCaster::toString($data['type'] ?? null),
            description: PayloadCaster::toNullableString($data['description'] ?? null),
            isPublic: PayloadCaster::toBool($data['public'] ?? null, false),
            parameters: $parameters,
            createdAt: DateTimeFormatter::parseNullableIso8601($data['createdAt'] ?? null),
        );
    }
}
