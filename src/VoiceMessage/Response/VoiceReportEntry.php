<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Response;

use LiveUX\NetgsmBundle\VoiceMessage\Enum\VoiceCallStatus;

/**
 * Single delivery report row returned by `POST /voicesms/report`.
 */
final readonly class VoiceReportEntry
{
    public function __construct(
        public string $bulkId,
        public ?string $number,
        public ?VoiceCallStatus $status,
        public ?int $rawStatus,
        public ?string $keyPressed,
        public bool $notFound = false,
    ) {
    }
}
