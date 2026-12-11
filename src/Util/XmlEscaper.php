<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Util;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use SensitiveParameter;

/**
 * Escapes strings safely for XML 1.0 documents sent to Netgsm legacy APIs (Voice Message, Fax, Landline).
 *
 * Strips illegal XML 1.0 control characters and rejects invalid UTF-8 byte sequences so
 * `htmlspecialchars()` can never silently collapse a tag value into an empty string.
 *
 * @internal
 */
final class XmlEscaper
{
    private const string SAFE_XML_ASCII = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz +_-.:/@';

    public static function escape(#[SensitiveParameter] string $value): string
    {
        if ($value === '' || strspn($value, self::SAFE_XML_ASCII) === strlen($value)) {
            return $value;
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new ConfigurationException('XML payload contains invalid UTF-8 byte sequences.');
        }

        $clean = (string) preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}\x{FFFE}\x{FFFF}]/u', '', $value);

        return htmlspecialchars($clean, \ENT_XML1 | \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
