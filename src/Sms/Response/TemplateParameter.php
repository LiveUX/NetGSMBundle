<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Enum\TemplateParameterType;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Placeholder definition exposed on a Netgsm SMS template (`GET /templates`).
 */
final readonly class TemplateParameter
{
    public function __construct(
        public string $name,
        public ?TemplateParameterType $type,
        public string $rawType,
        public ?int $maxLength,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawType = PayloadCaster::toString($data['type'] ?? null);

        return new self(
            name: PayloadCaster::toString($data['name'] ?? null),
            type: TemplateParameterType::tryFrom($rawType),
            rawType: $rawType,
            maxLength: PayloadCaster::toNullableInt($data['maxLength'] ?? null),
        );
    }
}
