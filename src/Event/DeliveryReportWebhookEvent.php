<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Event;

use LiveUX\NetgsmBundle\Webhook\Payload\DeliveryReportWebhookPayload;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when Netgsm posts a verified delivery report batch to the bundle's report webhook route.
 */
final class DeliveryReportWebhookEvent extends Event
{
    public function __construct(
        public readonly DeliveryReportWebhookPayload $payload,
        public readonly Request $httpRequest,
    ) {
    }
}
