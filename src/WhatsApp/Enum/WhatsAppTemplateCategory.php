<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Enum;

/**
 * Meta/WhatsApp template billing categories (`POST /template/create`).
 */
enum WhatsAppTemplateCategory: string
{
    case MARKETING = 'MARKETING';
    case UTILITY = 'UTILITY';
    case AUTHENTICATION = 'AUTHENTICATION';
}
