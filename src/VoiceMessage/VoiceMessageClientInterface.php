<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage;

use DateTimeInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartDynamicVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceReportQuery;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceAudioEntry;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceAudioUploadResponse;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceCancelResponse;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceReportEntry;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceStartResponse;

/**
 * Strongly typed client for all Netgsm Voice Message (Sesli Mesaj) API endpoints.
 */
interface VoiceMessageClientInterface
{
    public function getAccountName(): string;

    public function getAccountConfig(): AccountConfig;

    /**
     * Initiates a simple TTS or pre-uploaded audio voice message (`POST /voicesms/send`).
     */
    public function startSimple(StartVoiceMessageRequest $request): VoiceStartResponse;

    /**
     * Initiates a dynamic multi-step voice message scenario (`POST /voicesms/send`).
     */
    public function startDynamic(StartDynamicVoiceMessageRequest $request): VoiceStartResponse;

    /**
     * Cancels a scheduled voice message job (`POST /voicesms/edit`).
     */
    public function cancel(string $bulkId): VoiceCancelResponse;

    /**
     * Uploads a `.wav` audio file (max 4 MB) for voice message playback (`POST /voicesms/upload`).
     */
    public function uploadAudio(string $filePath, ?string $filename = null): VoiceAudioUploadResponse;

    /**
     * Lists uploaded audio files within a date range (max 30-day span) (`POST /voicesms/uploadlist`).
     *
     * @return list<VoiceAudioEntry>
     */
    public function listAudioFiles(DateTimeInterface $startAt, DateTimeInterface $stopAt): array;

    /**
     * Queries voice message delivery reports and DTMF keypresses (`POST /voicesms/report`).
     *
     * @return list<VoiceReportEntry>
     */
    public function getReports(VoiceReportQuery $query): array;
}
