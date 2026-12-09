<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Enum;

/**
 * Communication channel type for IYS commercial consent records.
 */
enum ConsentType: string
{
    case ARAMA = 'ARAMA';
    case MESAJ = 'MESAJ';
    case EPOSTA = 'EPOSTA';
}
