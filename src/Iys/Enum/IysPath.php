<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Enum;

/**
 * Channel origin path accepted by Netgsm IYS API v1 (`SMSAPI` is default when omitted).
 */
enum IysPath: string
{
    case SANTRAL = 'SANTRAL';
    case SMSAPI = 'SMSAPI';
    case WEBPORTAL = 'WEBPORTAL';
}
