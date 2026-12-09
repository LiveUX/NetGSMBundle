<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Enum;

/**
 * Recipient classification in Turkish IYS (Individual vs. Merchant).
 */
enum RecipientType: string
{
    case BIREYSEL = 'BIREYSEL';
    case TACIR = 'TACIR';
}
