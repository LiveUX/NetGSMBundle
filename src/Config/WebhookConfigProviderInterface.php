<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Config;

/**
 * Resolves Netgsm webhook receiver configuration at runtime.
 *
 * By default, {@see NetgsmConfig} implements this interface from `liveux_netgsm.webhooks.*`
 * YAML/env configuration. Decorate this service (e.g., with `#[AsDecorator(WebhookConfigProviderInterface::class)]`)
 * to load or rotate webhook secret headers dynamically from an Admin Panel or database.
 */
interface WebhookConfigProviderInterface
{
    public function isWebhooksEnabled(): bool;

    public function isUnauthenticatedWebhooksAllowed(): bool;

    public function getReportWebhookHeader(): ?string;

    public function getInboxWebhookHeader(): ?string;

    public function getWhatsappWebhookHeader(): ?string;

    public function getVoiceWebhookHeader(): ?string;

    public function getIysWebhookHeader(): ?string;
}
