<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Response;

/**
 * Response returned by `POST /voicesms/edit` when cancelling a scheduled voice message job.
 */
final readonly class VoiceCancelResponse
{
    public function __construct(
        public int $code,
        public string $message,
        public string $bulkId,
    ) {
    }
}
