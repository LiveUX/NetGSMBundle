<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Landline\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Single incoming voicemail recording returned by `POST /voicesms/receive`.
 */
final readonly class VoicemailEntry
{
    public function __construct(
        public string $audioId,
        public string $sender,
        public string $dateRaw,
        public int $durationSeconds,
        public string $fileUrl,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            audioId: PayloadCaster::toString($data['audioid'] ?? null),
            sender: trim(PayloadCaster::toString($data['sender'] ?? null), '"'),
            dateRaw: PayloadCaster::toString($data['date'] ?? null),
            durationSeconds: PayloadCaster::toInt($data['duration'] ?? null),
            fileUrl: PayloadCaster::toString($data['file'] ?? null),
        );
    }
}
