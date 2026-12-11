<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp;

use LiveUX\NetgsmBundle\Config\AccountConfig;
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
 * Full-featured client for all 18 Netgsm WhatsApp Business API v1 endpoints.
 */
interface WhatsAppClientInterface
{
    public function getAccountName(): string;

    public function getAccountConfig(): AccountConfig;

    /**
     * Sends a free-form text message (`POST /messages/text`).
     */
    public function sendText(SendWhatsAppTextRequest|string $request, ?string $message = null, ?string $from = null): WhatsAppMessageResponse;

    /**
     * Sends an approved WhatsApp template message (`POST /messages/template`).
     */
    public function sendTemplate(SendWhatsAppTemplateRequest $request): WhatsAppMessageResponse;

    /**
     * Convenience helper for WhatsApp OTP verification via Netgsm's `netgsm_verify_code` authentication template.
     */
    public function sendOtp(
        string $to,
        #[SensitiveParameter]
        string $code,
        string $template = 'netgsm_verify_code',
        string $language = 'tr',
        ?string $from = null,
    ): WhatsAppMessageResponse;

    /**
     * Sends an image, video, document, or audio message (`POST /messages/{image|video|document|audio}`).
     */
    public function sendMedia(SendWhatsAppMediaRequest $request): WhatsAppMessageResponse;

    /**
     * Sends a geographic location pin (`POST /messages/location`).
     */
    public function sendLocation(SendWhatsAppLocationRequest $request): WhatsAppMessageResponse;

    /**
     * Sends an emoji reaction to a received message (`POST /messages/replyReaction`).
     */
    public function replyReaction(string $to, string $messageId, string $emoji, ?string $from = null): WhatsAppMessageResponse;

    /**
     * Marks an inbound WhatsApp message as read (`POST /messages/markAsRead`).
     */
    public function markAsRead(string $messageId, ?string $from = null): WhatsAppActionResponse;

    /**
     * Sets or updates the 6-digit WhatsApp two-step verification PIN (`POST /twoStepVerification`).
     */
    public function setTwoStepVerificationPin(
        #[SensitiveParameter]
        string $pin,
    ): WhatsAppActionResponse;

    /**
     * Queries paginated outbound and inbound conversation history (`POST /messages/list`).
     */
    public function listMessages(WhatsAppMessageListQuery $query): WhatsAppMessageListResponse;

    /**
     * Lists all WhatsApp message templates linked to the account (`GET /template/list`).
     */
    public function listTemplates(): WhatsAppTemplateListResponse;

    /**
     * Submits a new WhatsApp message template for Meta approval (`POST /template/create`).
     */
    public function createTemplate(CreateWhatsAppTemplateRequest $request): WhatsAppTemplateCreateResponse;

    /**
     * Replaces all components of an existing approved/rejected template (`POST /template/update`).
     *
     * @param list<array<string, mixed>> $components
     */
    public function updateTemplate(string $id, array $components): WhatsAppActionResponse;

    /**
     * Deletes a template across all languages (`POST /template/remove`).
     */
    public function removeTemplate(string $name): WhatsAppActionResponse;

    /**
     * Reads the WhatsApp Business profile settings (`GET /profile/setting`).
     */
    public function getBusinessProfile(): ?WhatsAppBusinessProfile;

    /**
     * Updates WhatsApp Business profile metadata (`POST /profile/setting`).
     */
    public function updateBusinessProfile(UpdateWhatsAppProfileRequest $request): WhatsAppActionResponse;

    /**
     * Uploads a new JPG or PNG business profile image (`POST /profile/image`).
     */
    public function uploadProfileImage(string $filePath, ?string $filename = null): WhatsAppActionResponse;
}
