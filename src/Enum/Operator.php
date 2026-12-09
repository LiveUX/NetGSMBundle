<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Mobile network operator classifications returned in Netgsm SMS v3 delivery reports and webhooks.
 */
enum Operator: string
{
    case VODAFONE = 'VODAFONE';
    case TURK_TELEKOM = 'TURK_TELEKOM';
    case TURKCELL = 'TURKCELL';
    case NETGSM = 'NETGSM';
    case AKONTEL = 'AKONTEL';
    case INTERNATIONAL = 'INTERNATIONAL';
    case UNKNOWN = 'UNKNOWN';

    /**
     * Maps a numeric Netgsm delivery report webhook `operator` code to its typed Operator enum.
     */
    public static function fromWebhookCode(int $code): self
    {
        if ($code >= 210 && $code <= 218) {
            return self::INTERNATIONAL;
        }

        return match ($code) {
            10 => self::VODAFONE,
            20 => self::TURK_TELEKOM,
            30 => self::TURKCELL,
            40, 41, 43 => self::NETGSM,
            45 => self::AKONTEL,
            default => self::UNKNOWN,
        };
    }
}
