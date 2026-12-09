<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Enum;

/**
 * Lifecycle statuses reported on Netgsm WhatsApp messages and status webhooks.
 */
enum WhatsAppMessageStatus: string
{
    case SENDING = 'sending';
    case SENT = 'sent';
    case DELIVERED = 'delivered';
    case READ = 'read';
    case FAILED = 'failed';
    case RECEIVED = 'received';
}
