<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Proxy;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\IysPath;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\Iys\IysClientInterface;
use LiveUX\NetgsmBundle\Iys\Request\SaveConsentsRequest;
use LiveUX\NetgsmBundle\Iys\Request\SaveIysWebhookRequest;
use LiveUX\NetgsmBundle\Iys\Request\SearchConsentsRequest;
use LiveUX\NetgsmBundle\Iys\Response\SaveConsentsResponse;
use LiveUX\NetgsmBundle\Iys\Response\SaveIysWebhookResponse;
use LiveUX\NetgsmBundle\Iys\Response\SearchConsentsResponse;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use SensitiveParameter;

/**
 * Dynamic default-account proxy for {@see IysClientInterface}.
 */
final readonly class DefaultIysClient implements IysClientInterface
{
    public function __construct(
        private NetgsmManagerInterface $manager,
    ) {
    }

    public function getAccountName(): string
    {
        return $this->manager->iys()->getAccountName();
    }

    public function getAccountConfig(): AccountConfig
    {
        return $this->manager->iys()->getAccountConfig();
    }

    public function searchConsents(SearchConsentsRequest $request): SearchConsentsResponse
    {
        return $this->manager->iys()->searchConsents($request);
    }

    public function searchConsent(
        string $recipient,
        RecipientType $recipientType,
        ConsentType $type,
        ?int $brandCode = null,
        ?IysPath $path = null,
        ?string $refId = null,
        ?string $requestId = null,
    ): SearchConsentsResponse {
        return $this->manager->iys()->searchConsent($recipient, $recipientType, $type, $brandCode, $path, $refId, $requestId);
    }

    public function saveConsents(SaveConsentsRequest $request): SaveConsentsResponse
    {
        return $this->manager->iys()->saveConsents($request);
    }

    public function saveWebhook(
        #[SensitiveParameter]
        SaveIysWebhookRequest|string $request,
        ?int $brandCode = null,
        ?IysPath $path = null,
        ?string $requestId = null,
    ): SaveIysWebhookResponse {
        return $this->manager->iys()->saveWebhook($request, $brandCode, $path, $requestId);
    }
}
