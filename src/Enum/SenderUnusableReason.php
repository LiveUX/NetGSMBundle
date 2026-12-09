<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Reason why a registered sender header cannot currently be used for SMS delivery.
 */
enum SenderUnusableReason: string
{
    case ROUTING_CODE_MISSING = 'ROUTING_CODE_MISSING';
    case SUBSCRIBER_NUMBER_RESTRICTED = 'SUBSCRIBER_NUMBER_RESTRICTED';
}
