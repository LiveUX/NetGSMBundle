<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Fax\Enum;

/**
 * Fax delivery statuses reported by `POST /fax/report`.
 */
enum FaxStatus: int
{
    case SENT = 1;
    case UNANSWERED = 2;
    case SENDING = 3;
    case QUEUED = 4;
    case FAILED_TO_START = 7;
    case ANSWERED_NOT_SENT = 9;
    case ALL = 100;
}
