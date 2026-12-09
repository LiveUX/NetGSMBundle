<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Represents a single field validation error entry returned inside `ApiError.violations`.
 */
final readonly class ApiViolation
{
    public function __construct(
        public string $field,
        public string $message,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            field: PayloadCaster::toString($data['field'] ?? null),
            message: PayloadCaster::toString($data['message'] ?? null),
        );
    }
}
