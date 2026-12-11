<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Delivery failure reasons reported by Netgsm SMS API v3 (`GET /report`, `GET /stats`, and webhook callbacks).
 */
enum FailReason: string
{
    case INVALID_NUMBER = 'INVALID_NUMBER';
    case NOT_SENT_TO_OPERATOR = 'NOT_SENT_TO_OPERATOR';
    case OPERATOR_REJECTED = 'OPERATOR_REJECTED';
    case OPERATOR_ERROR = 'OPERATOR_ERROR';
    case SEND_ERROR = 'SEND_ERROR';
    case DUPLICATE = 'DUPLICATE';
    case INSUFFICIENT_CREDIT = 'INSUFFICIENT_CREDIT';
    case BLACKLISTED = 'BLACKLISTED';
    case IYS_REJECTED = 'IYS_REJECTED';
    case IYS_ERROR = 'IYS_ERROR';
    case MESSAGE_NOT_CREATED = 'MESSAGE_NOT_CREATED';
    case INVALID_NUMBER_FORMAT = 'INVALID_NUMBER_FORMAT';
    case NTS_NOT_APPROVED = 'NTS_NOT_APPROVED';
    case REPORT_NOT_FORWARDED = 'REPORT_NOT_FORWARDED';
    case NO_INTERNATIONAL_PERMISSION = 'NO_INTERNATIONAL_PERMISSION';
    case TIMEOUT = 'TIMEOUT';
    case SMS_DISABLED_ON_DEVICE = 'SMS_DISABLED_ON_DEVICE';
    case DEVICE_NOT_SUPPORTED = 'DEVICE_NOT_SUPPORTED';
    case ROUTING_FAILED = 'ROUTING_FAILED';
    case OPERATOR_TIMEOUT = 'OPERATOR_TIMEOUT';
    case UNKNOWN_SUBSCRIBER = 'UNKNOWN_SUBSCRIBER';
    case ILLEGAL_SUBSCRIBER = 'ILLEGAL_SUBSCRIBER';
    case SYSTEM_ERROR = 'SYSTEM_ERROR';
    case UNKNOWN = 'UNKNOWN';

    /**
     * Derives the normalized FailReason from Netgsm delivery report webhook numeric `status` and `errorCode`.
     *
     * Per Netgsm SMS API v3 specification:
     * - `status = 1`: delivered (returns `null`).
     * - `status = 2`: undelivered; `errorCode` identifies the exact operator-level failure.
     * - Other status codes (`3..22`): the status code itself specifies the failure reason.
     */
    public static function fromWebhookStatusAndError(int $status, ?int $errorCode): ?self
    {
        if ($status === 1) {
            return null;
        }

        if ($status === 2) {
            return match ($errorCode) {
                111 => self::TIMEOUT,
                112 => self::SMS_DISABLED_ON_DEVICE,
                113 => self::DEVICE_NOT_SUPPORTED,
                114 => self::ROUTING_FAILED,
                115 => self::OPERATOR_TIMEOUT,
                116 => self::UNKNOWN_SUBSCRIBER,
                117 => self::ILLEGAL_SUBSCRIBER,
                119 => self::SYSTEM_ERROR,
                default => self::UNKNOWN,
            };
        }

        return match ($status) {
            3 => self::INVALID_NUMBER,
            4 => self::NOT_SENT_TO_OPERATOR,
            8 => self::OPERATOR_REJECTED,
            11 => self::OPERATOR_ERROR,
            12 => self::SEND_ERROR,
            13 => self::DUPLICATE,
            14 => self::INSUFFICIENT_CREDIT,
            15 => self::BLACKLISTED,
            16 => self::IYS_REJECTED,
            17 => self::IYS_ERROR,
            18 => self::MESSAGE_NOT_CREATED,
            19 => self::INVALID_NUMBER_FORMAT,
            20 => self::NTS_NOT_APPROVED,
            21 => self::REPORT_NOT_FORWARDED,
            22 => self::NO_INTERNATIONAL_PERMISSION,
            default => self::UNKNOWN,
        };
    }
}
