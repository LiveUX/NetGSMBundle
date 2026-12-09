<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Landline\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Single landline call detail record returned by `POST /voice/report`.
 */
final readonly class CallDetailEntry
{
    public function __construct(
        public string $caller,
        public string $called,
        public string $dateRaw,
        public string $duration,
        public string $callStatus,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            caller: PayloadCaster::toString($data['caller'] ?? null),
            called: PayloadCaster::toString($data['called'] ?? null),
            dateRaw: PayloadCaster::toString($data['date'] ?? null),
            duration: PayloadCaster::toString($data['duration'] ?? null),
            callStatus: PayloadCaster::toString($data['call_status'] ?? null),
        );
    }
}
