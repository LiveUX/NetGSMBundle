<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Event;

use LiveUX\NetgsmBundle\Webhook\Payload\WhatsAppWebhookPayload;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when Netgsm posts a WhatsApp sent, status, or inbound message callback to `/webhooks/netgsm/whatsapp`.
 */
final class WhatsAppWebhookEvent extends Event
{
    public function __construct(
        public readonly WhatsAppWebhookPayload $payload,
        public readonly Request $httpRequest,
    ) {
    }
}
