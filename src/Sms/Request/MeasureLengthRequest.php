<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;

/**
 * Request payload for `POST /length` (exact server-side SMS part & character-limit calculation).
 *
 * Per Netgsm SMS API v3, `$text` may be empty (`""`, returning `parts: 0`) and up to 10,000 characters.
 */
final readonly class MeasureLengthRequest
{
    public const int MAX_TEXT_LENGTH = 10000;

    public function __construct(
        public string $text,
        public ?SmsEncoding $encoding = null,
        public bool $alphanumericSender = true,
    ) {
        if (mb_strlen($text, 'UTF-8') > self::MAX_TEXT_LENGTH) {
            throw new ConfigurationException(sprintf('MeasureLengthRequest text cannot exceed %d characters.', self::MAX_TEXT_LENGTH));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(?AccountConfig $account = null): array
    {
        $payload = [
            'text' => $this->text,
            'alphanumericSender' => $this->alphanumericSender,
        ];

        $encoding = $this->encoding ?? $account?->defaultEncoding;
        if ($encoding !== null) {
            $payload['encoding'] = $encoding->value;
        }

        return $payload;
    }
}
