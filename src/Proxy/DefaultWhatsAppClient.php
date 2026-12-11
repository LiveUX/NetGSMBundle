<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Proxy;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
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
use LiveUX\NetgsmBundle\WhatsApp\WhatsAppClientInterface;
use SensitiveParameter;

/**
 * Dynamic default-account proxy for {@see WhatsAppClientInterface}.
 */
final readonly class DefaultWhatsAppClient implements WhatsAppClientInterface
{
    public function __construct(
        private NetgsmManagerInterface $manager,
    ) {
    }

    public function getAccountName(): string
    {
        return $this->manager->whatsapp()->getAccountName();
    }

    public function getAccountConfig(): AccountConfig
    {
        return $this->manager->whatsapp()->getAccountConfig();
    }

    public function sendText(SendWhatsAppTextRequest|string $request, ?string $message = null, ?string $from = null): WhatsAppMessageResponse
    {
        return $this->manager->whatsapp()->sendText($request, $message, $from);
    }

    public function sendTemplate(SendWhatsAppTemplateRequest $request): WhatsAppMessageResponse
    {
        return $this->manager->whatsapp()->sendTemplate($request);
    }

    public function sendOtp(
        string $to,
        #[SensitiveParameter]
        string $code,
        string $template = 'netgsm_verify_code',
        string $language = 'tr',
        ?string $from = null,
    ): WhatsAppMessageResponse {
        return $this->manager->whatsapp()->sendOtp($to, $code, $template, $language, $from);
    }

    public function sendMedia(SendWhatsAppMediaRequest $request): WhatsAppMessageResponse
    {
        return $this->manager->whatsapp()->sendMedia($request);
    }

    public function sendLocation(SendWhatsAppLocationRequest $request): WhatsAppMessageResponse
    {
        return $this->manager->whatsapp()->sendLocation($request);
    }

    public function replyReaction(string $to, string $messageId, string $emoji, ?string $from = null): WhatsAppMessageResponse
    {
        return $this->manager->whatsapp()->replyReaction($to, $messageId, $emoji, $from);
    }

    public function markAsRead(string $messageId, ?string $from = null): WhatsAppActionResponse
    {
        return $this->manager->whatsapp()->markAsRead($messageId, $from);
    }

    public function setTwoStepVerificationPin(
        #[SensitiveParameter]
        string $pin,
    ): WhatsAppActionResponse {
        return $this->manager->whatsapp()->setTwoStepVerificationPin($pin);
    }

    public function listMessages(WhatsAppMessageListQuery $query): WhatsAppMessageListResponse
    {
        return $this->manager->whatsapp()->listMessages($query);
    }

    public function listTemplates(): WhatsAppTemplateListResponse
    {
        return $this->manager->whatsapp()->listTemplates();
    }

    public function createTemplate(CreateWhatsAppTemplateRequest $request): WhatsAppTemplateCreateResponse
    {
        return $this->manager->whatsapp()->createTemplate($request);
    }

    public function updateTemplate(string $id, array $components): WhatsAppActionResponse
    {
        return $this->manager->whatsapp()->updateTemplate($id, $components);
    }

    public function removeTemplate(string $name): WhatsAppActionResponse
    {
        return $this->manager->whatsapp()->removeTemplate($name);
    }

    public function getBusinessProfile(): ?WhatsAppBusinessProfile
    {
        return $this->manager->whatsapp()->getBusinessProfile();
    }

    public function updateBusinessProfile(UpdateWhatsAppProfileRequest $request): WhatsAppActionResponse
    {
        return $this->manager->whatsapp()->updateBusinessProfile($request);
    }

    public function uploadProfileImage(string $filePath, ?string $filename = null): WhatsAppActionResponse
    {
        return $this->manager->whatsapp()->uploadProfileImage($filePath, $filename);
    }
}
