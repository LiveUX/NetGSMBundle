<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Request;

use DateTimeImmutable;
use DateTimeInterface;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\VoiceMessage\Enum\VoiceCallStatus;

/**
 * Query parameters for `POST /voicesms/report`.
 *
 * Automatically chooses Netgsm's `type` parameter:
 * - `0`: single `$bulkIds` entry
 * - `1`: multiple `$bulkIds` entries (adds `version=1`)
 * - `2`: date range (`$startAt` / `$stopAt`, max 24h span)
 */
final readonly class VoiceReportQuery
{
    /** Netgsm `tus=-1`: call was dropped/abandoned during the DTMF key prompt. */
    public const int KEY_ABANDONED = -1;

    /** Netgsm `tus=10`: recipient listened to the message without pressing any key. */
    public const int KEY_NONE = 10;

    /** @var list<string> */
    public array $bulkIds;

    public ?DateTimeImmutable $startAt;

    public ?DateTimeImmutable $stopAt;

    /**
     * @param array<int|string, string> $bulkIds
     */
    public function __construct(
        array $bulkIds = [],
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        public ?VoiceCallStatus $status = null,
        public ?int $keyPressed = null,
    ) {
        if ($keyPressed !== null && ($keyPressed < self::KEY_ABANDONED || $keyPressed > self::KEY_NONE)) {
            throw new ConfigurationException('VoiceReportQuery keyPressed must be between -1 (abandoned) and 10 (no key pressed).');
        }

        $normalizedBulkIds = [];
        foreach (array_values($bulkIds) as $bulkId) {
            $trimmedBulkId = trim($bulkId);
            if ($trimmedBulkId === '' || str_contains($trimmedBulkId, ',') || preg_match('/\s/', $trimmedBulkId) === 1) {
                throw new ConfigurationException('VoiceReportQuery bulkIds cannot be empty or contain commas/whitespace.');
            }
            $normalizedBulkIds[] = $trimmedBulkId;
        }
        if (($startAt === null) !== ($stopAt === null)) {
            throw new ConfigurationException('VoiceReportQuery requires both startAt and stopAt when querying by date range.');
        }
        if ($normalizedBulkIds !== [] && $startAt !== null) {
            throw new ConfigurationException('VoiceReportQuery cannot combine bulkIds with startAt/stopAt date range filters.');
        }
        if ($normalizedBulkIds === [] && $startAt === null) {
            throw new ConfigurationException('VoiceReportQuery requires either at least one bulkId or both startAt and stopAt.');
        }

        $this->bulkIds = $normalizedBulkIds;
        $this->startAt = $startAt !== null ? DateTimeFormatter::toTurkeyTime($startAt) : null;
        $this->stopAt = $stopAt !== null ? DateTimeFormatter::toTurkeyTime($stopAt) : null;

        if ($this->startAt !== null && $this->stopAt !== null && $this->stopAt < $this->startAt) {
            throw new ConfigurationException('VoiceReportQuery stopAt cannot be earlier than startAt.');
        }
    }
}
