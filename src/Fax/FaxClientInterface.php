<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Fax;

use DateTimeInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Fax\Request\FaxReportQuery;
use LiveUX\NetgsmBundle\Fax\Request\SendFaxRequest;
use LiveUX\NetgsmBundle\Fax\Response\FaxReportEntry;
use LiveUX\NetgsmBundle\Fax\Response\FaxSendResponse;
use LiveUX\NetgsmBundle\Fax\Response\FaxUploadResponse;
use LiveUX\NetgsmBundle\Fax\Response\IncomingFaxEntry;

/**
 * Strongly typed client for all Netgsm Fax API endpoints (`/fax/send`, `/fax/receive`, `/fax/report`).
 */
interface FaxClientInterface
{
    public function getAccountName(): string;

    public function getAccountConfig(): AccountConfig;

    /**
     * Step 1: Uploads a fax document (PDF, DOC/DOCX, XLS/XLSX, JPG, PNG, GIF; max 8 MB) with a unique `$refId`.
     */
    public function uploadFile(string $filePath, ?string $refId = null, ?string $filename = null): FaxUploadResponse;

    /**
     * Step 2: Dispatches an already-uploaded fax document to one or more recipients (`parametre=2`).
     */
    public function send(SendFaxRequest $request): FaxSendResponse;

    /**
     * Convenience one-step helper that generates a unique reference ID, uploads the document, and sends the fax.
     *
     * @param list<string> $recipients
     */
    public function uploadAndSend(
        string $filePath,
        array $recipients,
        ?DateTimeInterface $startAt = null,
        ?DateTimeInterface $stopAt = null,
        ?string $filename = null,
    ): FaxSendResponse;

    /**
     * Lists incoming faxes received within a date range (max 30-day span) (`POST /fax/receive`).
     *
     * @return list<IncomingFaxEntry>
     */
    public function getIncomingFaxes(DateTimeInterface $startAt, DateTimeInterface $stopAt): array;

    /**
     * Queries fax transmission reports (`POST /fax/report`).
     *
     * @return list<FaxReportEntry>
     */
    public function getReports(FaxReportQuery $query): array;
}
