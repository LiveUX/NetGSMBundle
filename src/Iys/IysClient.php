<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Http\IysHttpClientInterface;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\IysPath;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\Iys\Request\ConsentQueryItem;
use LiveUX\NetgsmBundle\Iys\Request\SaveConsentsRequest;
use LiveUX\NetgsmBundle\Iys\Request\SaveIysWebhookRequest;
use LiveUX\NetgsmBundle\Iys\Request\SearchConsentsRequest;
use LiveUX\NetgsmBundle\Iys\Response\SaveConsentsResponse;
use LiveUX\NetgsmBundle\Iys\Response\SaveIysWebhookResponse;
use LiveUX\NetgsmBundle\Iys\Response\SearchConsentsResponse;
use SensitiveParameter;

/**
 * Default implementation of {@see IysClientInterface} targeting Netgsm IYS API v1.
 */
final readonly class IysClient implements IysClientInterface
{
    public function __construct(
        private AccountConfig $account,
        private IysHttpClientInterface $httpClient,
    ) {
    }

    public function getAccountName(): string
    {
        return $this->account->name;
    }

    public function getAccountConfig(): AccountConfig
    {
        return $this->account;
    }

    public function searchConsents(SearchConsentsRequest $request): SearchConsentsResponse
    {
        $query = $request->toQueryArray($this->account);
        $data = $this->httpClient->request($this->account, 'GET', '/consents', $query, null, $request->requestId);

        return SearchConsentsResponse::fromArray($data);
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
        return $this->searchConsents(new SearchConsentsRequest(
            items: [new ConsentQueryItem($recipient, $recipientType, $type)],
            brandCode: $brandCode,
            path: $path,
            refId: $refId,
            requestId: $requestId,
        ));
    }

    public function saveConsents(SaveConsentsRequest $request): SaveConsentsResponse
    {
        $payload = $request->toArray($this->account);
        $data = $this->httpClient->request($this->account, 'POST', '/consents', [], $payload, $request->requestId);

        return SaveConsentsResponse::fromArray($data);
    }

    public function saveWebhook(
        #[SensitiveParameter]
        SaveIysWebhookRequest|string $request,
        ?int $brandCode = null,
        ?IysPath $path = null,
        ?string $requestId = null,
    ): SaveIysWebhookResponse {
        $dto = is_string($request) ? new SaveIysWebhookRequest($request, $brandCode, $path, $requestId) : $request;
        $payload = $dto->toArray($this->account);
        $data = $this->httpClient->request($this->account, 'POST', '/webhooks', [], $payload, $dto->requestId);

        return SaveIysWebhookResponse::fromArray($data);
    }
}
