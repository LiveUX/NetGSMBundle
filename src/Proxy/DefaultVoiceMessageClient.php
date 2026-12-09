<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Proxy;

use DateTimeInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartDynamicVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceReportQuery;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceAudioUploadResponse;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceCancelResponse;
use LiveUX\NetgsmBundle\VoiceMessage\Response\VoiceStartResponse;
use LiveUX\NetgsmBundle\VoiceMessage\VoiceMessageClientInterface;

/**
 * Dynamic default-account proxy for {@see VoiceMessageClientInterface}.
 */
final readonly class DefaultVoiceMessageClient implements VoiceMessageClientInterface
{
    public function __construct(
        private NetgsmManagerInterface $manager,
    ) {
    }

    public function getAccountName(): string
    {
        return $this->manager->voiceMessage()->getAccountName();
    }

    public function getAccountConfig(): AccountConfig
    {
        return $this->manager->voiceMessage()->getAccountConfig();
    }

    public function startSimple(StartVoiceMessageRequest $request): VoiceStartResponse
    {
        return $this->manager->voiceMessage()->startSimple($request);
    }

    public function startDynamic(StartDynamicVoiceMessageRequest $request): VoiceStartResponse
    {
        return $this->manager->voiceMessage()->startDynamic($request);
    }

    public function cancel(string $bulkId): VoiceCancelResponse
    {
        return $this->manager->voiceMessage()->cancel($bulkId);
    }

    public function uploadAudio(string $filePath, ?string $filename = null): VoiceAudioUploadResponse
    {
        return $this->manager->voiceMessage()->uploadAudio($filePath, $filename);
    }

    public function listAudioFiles(DateTimeInterface $startAt, DateTimeInterface $stopAt): array
    {
        return $this->manager->voiceMessage()->listAudioFiles($startAt, $stopAt);
    }

    public function getReports(VoiceReportQuery $query): array
    {
        return $this->manager->voiceMessage()->getReports($query);
    }
}
