<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Per-item rejection reasons returned in `rejectedItems` on partial acceptance or `NO_DELIVERABLE_MESSAGES`.
 */
enum RejectionReason: string
{
    case INVALID_RECIPIENT = 'INVALID_RECIPIENT';
    case INVALID_MESSAGE = 'INVALID_MESSAGE';
    case MESSAGE_TOO_LONG = 'MESSAGE_TOO_LONG';
    case MALFORMED_ENTRY = 'MALFORMED_ENTRY';
    case DUPLICATE_RECIPIENT = 'DUPLICATE_RECIPIENT';
    case NO_INTERNATIONAL_PERMISSION = 'NO_INTERNATIONAL_PERMISSION';
}
