<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Response;

/**
 * Uploaded voice audio metadata returned by `POST /voicesms/uploadlist`.
 */
final readonly class VoiceAudioEntry
{
    public function __construct(
        public string $audioId,
        public string $senderPhone,
        public string $uploadedAtRaw,
        public int $durationSeconds,
        public string $fileUrl,
    ) {
    }
}
