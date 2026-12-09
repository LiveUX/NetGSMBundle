<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Queueing status returned by Netgsm SMS v3 when a send job is accepted (`202 Accepted`).
 */
enum SmsJobStatus: string
{
    case QUEUED = 'QUEUED';
    case SCHEDULED = 'SCHEDULED';
}
