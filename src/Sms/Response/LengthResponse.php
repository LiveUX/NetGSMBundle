<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Response returned by `POST /length` matching Netgsm's exact server-side SMS segmentation logic.
 */
final readonly class LengthResponse
{
    public function __construct(
        public SmsEncoding $encoding,
        public int $length,
        public int $parts,
        public int $limit,
        public bool $fits,
        public int $remaining,
        public int $remainingUntilNextPart,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            encoding: SmsEncoding::tryFrom(strtoupper(trim(PayloadCaster::toString($data['encoding'] ?? null)))) ?? SmsEncoding::DEFAULT,
            length: PayloadCaster::toInt($data['length'] ?? null),
            parts: PayloadCaster::toInt($data['parts'] ?? null),
            limit: PayloadCaster::toInt($data['limit'] ?? null),
            fits: PayloadCaster::toBool($data['fits'] ?? null, false),
            remaining: PayloadCaster::toInt($data['remaining'] ?? null),
            remainingUntilNextPart: PayloadCaster::toInt($data['remainingUntilNextPart'] ?? null),
        );
    }
}
