<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Proxy;

use DateTimeInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Fax\FaxClientInterface;
use LiveUX\NetgsmBundle\Fax\Request\FaxReportQuery;
use LiveUX\NetgsmBundle\Fax\Request\SendFaxRequest;
use LiveUX\NetgsmBundle\Fax\Response\FaxSendResponse;
use LiveUX\NetgsmBundle\Fax\Response\FaxUploadResponse;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;

/**
 * Dynamic default-account proxy for {@see FaxClientInterface}.
 */
final readonly class DefaultFaxClient implements FaxClientInterface
{
    public function __construct(
        private NetgsmManagerInterface $manager,
    ) {
    }

    public function getAccountName(): string
    {
        return $this->manager->fax()->getAccountName();
    }

    public function getAccountConfig(): AccountConfig
    {
        return $this->manager->fax()->getAccountConfig();
    }

    public function uploadFile(string $filePath, ?string $refId = null, ?string $filename = null): FaxUploadResponse
    {
        return $this->manager->fax()->uploadFile($filePath, $refId, $filename);
    }

    public function send(SendFaxRequest $request): FaxSendResponse
    {
        return $this->manager->fax()->send($request);
    }

    public function uploadAndSend(
        string $filePath,
        array $recipients,
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        ?string $filename = null,
    ): FaxSendResponse {
        return $this->manager->fax()->uploadAndSend($filePath, $recipients, $startAt, $stopAt, $filename);
    }

    public function getIncomingFaxes(DateTimeInterface $startAt, DateTimeInterface $stopAt): array
    {
        return $this->manager->fax()->getIncomingFaxes($startAt, $stopAt);
    }

    public function getReports(FaxReportQuery $query): array
    {
        return $this->manager->fax()->getReports($query);
    }
}
