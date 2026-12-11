<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\IysPath;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\Iys\Request\SaveConsentsRequest;
use LiveUX\NetgsmBundle\Iys\Request\SaveIysWebhookRequest;
use LiveUX\NetgsmBundle\Iys\Request\SearchConsentsRequest;
use LiveUX\NetgsmBundle\Iys\Response\SaveConsentsResponse;
use LiveUX\NetgsmBundle\Iys\Response\SaveIysWebhookResponse;
use LiveUX\NetgsmBundle\Iys\Response\SearchConsentsResponse;
use SensitiveParameter;

/**
 * Strongly typed client for Netgsm IYS (İleti Yönetim Sistemi) REST API v1 (`/iys/v1`).
 */
interface IysClientInterface
{
    public function getAccountName(): string;

    public function getAccountConfig(): AccountConfig;

    /**
     * Queries single or bulk (up to 1,000) IYS consent statuses (`GET /consents`).
     */
    public function searchConsents(SearchConsentsRequest $request): SearchConsentsResponse;

    /**
     * Convenience helper to query one recipient's IYS consent status (`GET /consents`).
     */
    public function searchConsent(
        string $recipient,
        RecipientType $recipientType,
        ConsentType $type,
        ?int $brandCode = null,
        ?IysPath $path = null,
        ?string $refId = null,
        ?string $requestId = null,
    ): SearchConsentsResponse;

    /**
     * Registers up to 500 consent records in IYS (`POST /consents`).
     */
    public function saveConsents(SaveConsentsRequest $request): SaveConsentsResponse;

    /**
     * Registers or updates the IYS callback webhook URL for a brand (`POST /webhooks`).
     */
    public function saveWebhook(
        #[SensitiveParameter]
        SaveIysWebhookRequest|string $request,
        ?int $brandCode = null,
        ?IysPath $path = null,
        ?string $requestId = null,
    ): SaveIysWebhookResponse;
}
