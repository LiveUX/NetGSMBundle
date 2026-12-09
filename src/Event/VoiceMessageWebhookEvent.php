<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Event;

use LiveUX\NetgsmBundle\Webhook\Payload\VoiceMessageWebhookPayload;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when Netgsm posts a Voice Message call-outcome callback to `/webhooks/netgsm/voice`.
 */
final class VoiceMessageWebhookEvent extends Event
{
    public function __construct(
        public readonly VoiceMessageWebhookPayload $payload,
        public readonly Request $httpRequest,
    ) {
    }
}
