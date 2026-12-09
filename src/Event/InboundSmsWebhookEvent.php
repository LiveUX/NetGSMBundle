<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Event;

use LiveUX\NetgsmBundle\Webhook\Payload\InboundSmsWebhookPayload;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when Netgsm posts a verified inbound SMS message to the bundle's inbox webhook route.
 */
final class InboundSmsWebhookEvent extends Event
{
    public function __construct(
        public readonly InboundSmsWebhookPayload $payload,
        public readonly Request $httpRequest,
    ) {
    }
}
