<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Enum;

/**
 * Supported WhatsApp media message endpoint types.
 */
enum WhatsAppMediaType: string
{
    case IMAGE = 'image';
    case VIDEO = 'video';
    case DOCUMENT = 'document';
    case AUDIO = 'audio';
}
