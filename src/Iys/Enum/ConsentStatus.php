<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Enum;

/**
 * Commercial message consent decision stored in IYS.
 */
enum ConsentStatus: string
{
    case ONAY = 'ONAY';
    case RET = 'RET';
}
