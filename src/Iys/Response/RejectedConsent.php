<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Single rejected consent entry reported under `data.erroritem` on `POST /iys/v1/consents`.
 */
final readonly class RejectedConsent
{
    public function __construct(
        public int $index,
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
            index: PayloadCaster::toInt($data['index'] ?? null),
            field: PayloadCaster::toString($data['field'] ?? null),
            message: PayloadCaster::toString($data['message'] ?? null),
        );
    }
}
