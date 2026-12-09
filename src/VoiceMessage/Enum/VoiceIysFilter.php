<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Enum;

/**
 * Legacy Netgsm IYS filter values used by Voice Message API (`0`, `11`, `12`).
 */
enum VoiceIysFilter: string
{
    case INFORMATIONAL = '0';
    case INDIVIDUAL = '11';
    case MERCHANT = '12';
}
