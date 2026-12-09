<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Character encoding modes supported by Netgsm SMS API v3.
 *
 * - {@see self::DEFAULT}: Standard GSM-7 character set (160 chars single part, 153 chars per multipart segment).
 * - {@see self::TURKISH}: GSM-7 with Turkish national language shift tables (supports ç, ğ, ı, İ, ö, ş, ü).
 * - {@see self::UNICODE}: UCS-2 / UTF-16 encoding for emojis and non-Latin alphabets (70 chars single part).
 */
enum SmsEncoding: string
{
    case DEFAULT = 'DEFAULT';
    case TURKISH = 'TURKISH';
    case UNICODE = 'UNICODE';
}
