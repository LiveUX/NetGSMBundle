<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Request payload for `POST /messages/text`.
 */
final readonly class SendWhatsAppTextRequest
{
    public const int MAX_MESSAGE_LENGTH = 4096;

    public string $to;

    public function __construct(
        string $to,
        public string $message,
        public ?string $from = null,
    ) {
        $trimmedTo = trim($to);
        if ($trimmedTo === '') {
            throw new ConfigurationException('SendWhatsAppTextRequest recipient "to" cannot be empty.');
        }
        if (trim($message) === '') {
            throw new ConfigurationException('SendWhatsAppTextRequest message cannot be empty.');
        }
        if (mb_strlen($message, 'UTF-8') > self::MAX_MESSAGE_LENGTH) {
            throw new ConfigurationException(sprintf('SendWhatsAppTextRequest message cannot exceed %d characters.', self::MAX_MESSAGE_LENGTH));
        }

        $this->to = $trimmedTo;
    }

    /**
     * @return array<string, string>
     */
    public function toArray(AccountConfig $account): array
    {
        $payload = [
            'to' => $this->to,
            'message' => $this->message,
        ];

        $from = PayloadCaster::toTrimmedStringOrNull($this->from) ?? $account->whatsappFrom;
        if ($from !== null) {
            $payload['from'] = $from;
        }

        return $payload;
    }
}
