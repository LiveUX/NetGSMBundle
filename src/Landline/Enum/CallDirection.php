<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Landline\Enum;

/**
 * Call direction filters accepted by Netgsm Landline Call Details (`POST /voice/report`).
 */
enum CallDirection: int
{
    case INCOMING = 1;
    case OUTGOING = 2;
    case MISSED = 3;
    case ALL = 4;
}
