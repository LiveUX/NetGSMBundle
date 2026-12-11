<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Config;

/**
 * Optional extension of {@see WebhookConfigProviderInterface} exposing IP/CIDR allowlisting
 * and request-body byte limits for incoming Netgsm webhooks.
 *
 * Implemented out of the box by {@see NetgsmConfig}; existing custom implementations of
 * {@see WebhookConfigProviderInterface} remain backward-compatible without implementing this interface.
 */
interface WebhookSecurityConfigProviderInterface extends WebhookConfigProviderInterface
{
    /**
     * Returns allowed source IPv4/IPv6 addresses or CIDR blocks (`[]` disables IP filtering).
     *
     * @return list<string>
     */
    public function getWebhookTrustedIps(): array;

    /**
     * Returns the maximum accepted webhook HTTP request body size in bytes (minimum `1024`).
     */
    public function getMaxWebhookPayloadBytes(): int;
}
