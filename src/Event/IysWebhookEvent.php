<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Event;

use LiveUX\NetgsmBundle\Webhook\Payload\IysWebhookPayload;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when Netgsm IYS posts asynchronous consent submission results or citizen-initiated
 * consent status changes to the bundle's `/iys` webhook route.
 */
final class IysWebhookEvent extends Event
{
    public function __construct(
        public readonly IysWebhookPayload $payload,
        public readonly Request $httpRequest,
    ) {
    }
}
