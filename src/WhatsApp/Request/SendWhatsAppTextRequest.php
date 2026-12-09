<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;

/**
 * Request payload for `POST /messages/text`.
 */
final readonly class SendWhatsAppTextRequest
{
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

        $from = $this->from !== null && trim($this->from) !== '' ? trim($this->from) : $account->whatsappFrom;
        if ($from !== null && trim($from) !== '') {
            $payload['from'] = trim($from);
        }

        return $payload;
    }
}
