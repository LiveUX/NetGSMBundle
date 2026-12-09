<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\VoiceMessage\Enum;

/**
 * Delivery and call outcome codes reported by Netgsm Voice Message reports (`POST /voicesms/report`) and webhooks.
 */
enum VoiceCallStatus: int
{
    case PENDING = 0;
    case ANSWERED = 1;
    case UNANSWERED = 2;
    case UNREACHABLE = 3;
    case INSUFFICIENT_BALANCE = 4;
    case CANCELLED = 5;
    case FAILED = 6;
    case BUSY = 7;
    case INVALID_NUMBER = 8;
    case EXPIRED = 9;
}
