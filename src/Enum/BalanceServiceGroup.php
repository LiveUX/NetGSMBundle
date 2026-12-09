<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Service group filters accepted by `GET /balance?service=...`.
 */
enum BalanceServiceGroup: string
{
    case SMS = 'sms';
    case OTP = 'otp';
    case VOICE = 'ses';
    case FAX = 'fax';
    case WHATSAPP = 'whatsapp';
    case PBX = 'santral';
    case NETSIPP = 'netsipp';
    case GSM = 'gsm';
    case INTERNET = 'internet';
    case NUMBER = 'numara';
    case AI = 'ai';
    case FEE = 'ucret';
}
