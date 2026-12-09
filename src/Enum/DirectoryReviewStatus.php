<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Moderation / review status returned by `POST /directory/send`.
 */
enum DirectoryReviewStatus: string
{
    case NONE = 'NONE';
    case ADMIN_APPROVAL = 'ADMIN_APPROVAL';
    case FORBIDDEN_WORD = 'FORBIDDEN_WORD';
    case UNKNOWN = 'UNKNOWN';
}
