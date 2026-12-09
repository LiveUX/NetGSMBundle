<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Delivery report states returned by `GET /report`, `GET /stats`, and normalized from webhook callbacks.
 */
enum DeliveryStatus: string
{
    case PENDING = 'PENDING';
    case DELIVERED = 'DELIVERED';
    case NOT_DELIVERED = 'NOT_DELIVERED';

    /**
     * Maps a numeric Netgsm delivery report webhook `status` code into a typed DeliveryStatus.
     *
     * Webhook callbacks only notify finalized outcomes (`1` = delivered, any other finalized code = not delivered).
     */
    public static function fromWebhookCode(int $code): self
    {
        if ($code === 1) {
            return self::DELIVERED;
        }

        return self::NOT_DELIVERED;
    }
}
