<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\PhoneNumberNormalizer;

/**
 * Represents a single recipient + message pair inside `POST /send`.
 */
final readonly class SmsMessageItem
{
    public string $recipient;

    /**
     * @param string $recipient          Recipient phone number (normalized to Netgsm SMS v3 format by default)
     * @param string $text               SMS text content
     * @param bool   $normalizeRecipient Set to false to preserve raw recipient format without local normalization
     */
    public function __construct(
        string $recipient,
        public string $text,
        public bool $normalizeRecipient = true,
    ) {
        if (trim($text) === '') {
            throw new ConfigurationException('SMS message text cannot be empty.');
        }

        if ($normalizeRecipient) {
            $this->recipient = PhoneNumberNormalizer::toSmsRecipient($recipient);
        } else {
            $trimmedRecipient = trim($recipient);
            if ($trimmedRecipient === '') {
                throw new ConfigurationException('SMS recipient phone number cannot be empty.');
            }
            $this->recipient = $trimmedRecipient;
        }
    }

    /**
     * @return array{text: string, recipient: string}
     */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'recipient' => $this->recipient,
        ];
    }
}
