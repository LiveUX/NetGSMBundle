<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Classification of registered sender headers (`GET /senders` and `GET /senders/default`).
 */
enum SenderType: string
{
    case ALPHANUMERIC = 'ALPHANUMERIC';
    case SUBSCRIBER_NUMBER = 'SUBSCRIBER_NUMBER';
    case UNKNOWN = 'UNKNOWN';
}
