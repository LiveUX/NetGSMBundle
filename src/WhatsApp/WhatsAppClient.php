<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Http\WhatsAppHttpClientInterface;
use LiveUX\NetgsmBundle\Util\UploadFileValidator;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMediaType;
use LiveUX\NetgsmBundle\WhatsApp\Request\CreateWhatsAppTemplateRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppLocationRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppMediaRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppTemplateRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppTextRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\UpdateWhatsAppProfileRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\WhatsAppMessageListQuery;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppActionResponse;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppBusinessProfile;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppMessageListResponse;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppMessageResponse;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppTemplateCreateResponse;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppTemplateListResponse;
use SensitiveParameter;

/**
 * Default implementation of {@see WhatsAppClientInterface} covering all 18 Netgsm WhatsApp API v1 endpoints.
 */
final readonly class WhatsAppClient implements WhatsAppClientInterface
{
    public function __construct(
        private AccountConfig $account,
        private WhatsAppHttpClientInterface $httpClient,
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

    public function sendText(SendWhatsAppTextRequest|string $request, ?string $message = null, ?string $from = null): WhatsAppMessageResponse
    {
        if (is_string($request)) {
            if ($message === null || trim($message) === '') {
                throw new ConfigurationException('WhatsApp text message cannot be empty.');
            }
            $dto = new SendWhatsAppTextRequest($request, $message, $from);
        } else {
            $dto = $request;
        }

        $data = $this->httpClient->requestJson($this->account, 'POST', '/messages/text', $dto->toArray($this->account));

        return WhatsAppMessageResponse::fromArray($data);
    }

    public function sendTemplate(SendWhatsAppTemplateRequest $request): WhatsAppMessageResponse
    {
        $data = $this->httpClient->requestJson($this->account, 'POST', '/messages/template', $request->toArray($this->account));

        return WhatsAppMessageResponse::fromArray($data);
    }

    public function sendOtp(
        string $to,
        #[SensitiveParameter]
        string $code,
        string $template = 'netgsm_verify_code',
        string $language = 'tr',
        ?string $from = null,
    ): WhatsAppMessageResponse {
        $trimmedCode = trim($code);
        if ($trimmedCode === '') {
            throw new ConfigurationException('WhatsApp OTP verification code cannot be empty.');
        }

        return $this->sendTemplate(new SendWhatsAppTemplateRequest(
            to: $to,
            template: $template,
            language: $language,
            components: [
                [
                    'type' => 'body',
                    'parameters' => [
                        ['type' => 'text', 'text' => $trimmedCode],
                    ],
                ],
                [
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => 0,
                    'parameters' => [
                        ['type' => 'text', 'text' => $trimmedCode],
                    ],
                ],
            ],
            from: $from,
        ));
    }

    public function sendMedia(SendWhatsAppMediaRequest $request): WhatsAppMessageResponse
    {
        $path = '/messages/' . $request->mediaType->value;
        $from = $this->resolveFrom($request->from);
        $caption = $request->mediaType === WhatsAppMediaType::AUDIO ? null : $request->caption;

        if ($request->isFileUpload()) {
            $fields = [
                'to' => $request->to,
                'type' => 'file',
            ];
            if ($caption !== null && trim($caption) !== '') {
                $fields['caption'] = $caption;
            }
            if ($from !== null) {
                $fields['from'] = $from;
            }

            $maxBytes = SendWhatsAppMediaRequest::maxBytesForMediaType($request->mediaType);
            $fileSpec = [];
            if ($request->fileContent !== null) {
                $fileSpec['content'] = $request->fileContent;
                $fileSpec['maxBytes'] = $maxBytes;
                if ($request->filename !== null) {
                    $fileSpec['filename'] = $request->filename;
                }
            } elseif ($request->filePath !== null) {
                $fileSpec = UploadFileValidator::validateAndResolve(
                    filePath: $request->filePath,
                    filename: $request->filename,
                    allowedExtensions: [],
                    maxBytes: $maxBytes,
                    context: 'WhatsAppClient::sendMedia()',
                );
            }
            if ($request->mimeType !== null && trim($request->mimeType) !== '') {
                $fileSpec['mime'] = trim($request->mimeType);
            }

            $data = $this->httpClient->requestMultipart($this->account, $path, $fields, ['file' => $fileSpec]);

            return WhatsAppMessageResponse::fromArray($data);
        }

        if ($request->link === null) {
            throw new ConfigurationException('SendWhatsAppMediaRequest requires a valid URL link when not uploading a file.');
        }

        $payload = [
            'to' => $request->to,
            'type' => 'url',
            'link' => $request->link,
        ];
        if ($caption !== null && trim($caption) !== '') {
            $payload['caption'] = $caption;
        }
        if ($from !== null) {
            $payload['from'] = $from;
        }

        $data = $this->httpClient->requestJson($this->account, 'POST', $path, $payload);

        return WhatsAppMessageResponse::fromArray($data);
    }

    public function sendLocation(SendWhatsAppLocationRequest $request): WhatsAppMessageResponse
    {
        $data = $this->httpClient->requestJson($this->account, 'POST', '/messages/location', $request->toArray($this->account));

        return WhatsAppMessageResponse::fromArray($data);
    }

    public function replyReaction(string $to, string $messageId, string $emoji, ?string $from = null): WhatsAppMessageResponse
    {
        $trimmedTo = trim($to);
        $trimmedMessageId = trim($messageId);
        if ($trimmedTo === '' || $trimmedMessageId === '') {
            throw new ConfigurationException('WhatsApp replyReaction() requires non-empty "to" and "messageId".');
        }

        $payload = [
            'to' => $trimmedTo,
            'message_id' => $trimmedMessageId,
            'emoji' => $emoji,
        ];
        $effectiveFrom = $this->resolveFrom($from);
        if ($effectiveFrom !== null) {
            $payload['from'] = $effectiveFrom;
        }

        $data = $this->httpClient->requestJson($this->account, 'POST', '/messages/replyReaction', $payload);

        return WhatsAppMessageResponse::fromArray($data);
    }

    public function markAsRead(string $messageId, ?string $from = null): WhatsAppActionResponse
    {
        $trimmedMessageId = trim($messageId);
        if ($trimmedMessageId === '') {
            throw new ConfigurationException('WhatsApp markAsRead() requires a non-empty "messageId".');
        }

        $payload = ['message_id' => $trimmedMessageId];
        $effectiveFrom = $this->resolveFrom($from);
        if ($effectiveFrom !== null) {
            $payload['from'] = $effectiveFrom;
        }

        $data = $this->httpClient->requestJson($this->account, 'POST', '/messages/markAsRead', $payload);

        return WhatsAppActionResponse::fromArray($data);
    }

    public function setTwoStepVerificationPin(
        #[SensitiveParameter]
        string $pin,
    ): WhatsAppActionResponse {
        $trimmed = trim($pin);
        if (preg_match('/^\d{6}\z/', $trimmed) !== 1) {
            throw new ConfigurationException('WhatsApp two-step verification PIN must be exactly 6 numeric digits.');
        }

        $data = $this->httpClient->requestJson($this->account, 'POST', '/twoStepVerification', ['pin' => $trimmed]);

        return WhatsAppActionResponse::fromArray($data);
    }

    public function listMessages(WhatsAppMessageListQuery $query): WhatsAppMessageListResponse
    {
        $data = $this->httpClient->requestJson($this->account, 'POST', '/messages/list', $query->toArray($this->account));

        return WhatsAppMessageListResponse::fromArray($data);
    }

    public function listTemplates(): WhatsAppTemplateListResponse
    {
        $data = $this->httpClient->requestJson($this->account, 'GET', '/template/list');

        return WhatsAppTemplateListResponse::fromArray($data);
    }

    public function createTemplate(CreateWhatsAppTemplateRequest $request): WhatsAppTemplateCreateResponse
    {
        $data = $this->httpClient->requestJson($this->account, 'POST', '/template/create', $request->toArray());

        return WhatsAppTemplateCreateResponse::fromArray($data);
    }

    public function updateTemplate(string $id, array $components): WhatsAppActionResponse
    {
        $trimmedId = trim($id);
        if ($trimmedId === '') {
            throw new ConfigurationException('WhatsApp updateTemplate() requires a non-empty template "id".');
        }

        $normalizedComponents = array_is_list($components) ? $components : array_values($components);
        if ($normalizedComponents === []) {
            throw new ConfigurationException('WhatsApp updateTemplate() requires at least one component definition.');
        }
        foreach ($normalizedComponents as $component) {
            /* @phpstan-ignore function.alreadyNarrowedType */
            if (!is_array($component) || $component === [] || array_is_list($component)) {
                throw new ConfigurationException('WhatsApp updateTemplate() components must be non-empty associative arrays.');
            }
        }

        $data = $this->httpClient->requestJson($this->account, 'POST', '/template/update', [
            'id' => $trimmedId,
            'components' => $normalizedComponents,
        ]);

        return WhatsAppActionResponse::fromArray($data);
    }

    public function removeTemplate(string $name): WhatsAppActionResponse
    {
        $trimmedName = trim($name);
        if ($trimmedName === '') {
            throw new ConfigurationException('WhatsApp removeTemplate() requires a non-empty template "name".');
        }

        $data = $this->httpClient->requestJson($this->account, 'POST', '/template/remove', ['name' => $trimmedName]);

        return WhatsAppActionResponse::fromArray($data);
    }

    public function getBusinessProfile(): ?WhatsAppBusinessProfile
    {
        $data = $this->httpClient->requestJson($this->account, 'GET', '/profile/setting');
        $list = $data['data'] ?? null;
        if (is_array($list) && !array_is_list($list) && is_array($list['data'] ?? null)) {
            $list = $list['data'];
        }
        if (!is_array($list) || $list === []) {
            return null;
        }

        if (isset($list[0]) && is_array($list[0])) {
            return WhatsAppBusinessProfile::fromArray($list[0]);
        }

        if (!array_is_list($list)) {
            return WhatsAppBusinessProfile::fromArray($list);
        }

        return null;
    }

    public function updateBusinessProfile(UpdateWhatsAppProfileRequest $request): WhatsAppActionResponse
    {
        $data = $this->httpClient->requestJson($this->account, 'POST', '/profile/setting', $request->toArray());

        return WhatsAppActionResponse::fromArray($data);
    }

    public function uploadProfileImage(string $filePath, ?string $filename = null): WhatsAppActionResponse
    {
        $fileSpec = UploadFileValidator::validateAndResolve(
            filePath: $filePath,
            filename: $filename,
            allowedExtensions: ['jpg', 'jpeg', 'png'],
            maxBytes: 5_242_880,
            context: 'WhatsAppClient::uploadProfileImage()',
        );

        $data = $this->httpClient->requestMultipart(
            $this->account,
            '/profile/image',
            ['type' => 'file'],
            ['file' => $fileSpec],
        );

        return WhatsAppActionResponse::fromArray($data);
    }

    private function resolveFrom(?string $explicitFrom): ?string
    {
        if ($explicitFrom !== null && trim($explicitFrom) !== '') {
            return trim($explicitFrom);
        }

        return $this->account->whatsappFrom;
    }
}
