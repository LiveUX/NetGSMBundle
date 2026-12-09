<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Response;

/**
 * Response returned by `POST /voicesms/send` (e.g. `00 123456`).
 */
final readonly class VoiceStartResponse
{
    public function __construct(
        public string $code,
        public string $bulkId,
        public bool $hasDateWarning,
    ) {
    }
}
