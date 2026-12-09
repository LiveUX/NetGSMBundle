<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Response;

/**
 * Response returned by `POST /voicesms/upload` containing the uploaded WAV file's `audioId`.
 */
final readonly class VoiceAudioUploadResponse
{
    public function __construct(
        public string $audioId,
    ) {
    }
}
