<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;

/**
 * Single recipient lookup criterion inside `GET /iys/v1/consents`.
 */
final readonly class ConsentQueryItem
{
    public string $recipient;

    public function __construct(
        string $recipient,
        public RecipientType $recipientType,
        public ConsentType $type,
        public ?string $refId = null,
    ) {
        $trimmed = trim($recipient);
        if ($trimmed === '') {
            throw new ConfigurationException('ConsentQueryItem recipient cannot be empty.');
        }

        $this->recipient = $trimmed;
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        $data = [
            'recipient' => $this->recipient,
            'recipientType' => $this->recipientType->value,
            'type' => $this->type->value,
        ];

        if ($this->refId !== null && trim($this->refId) !== '') {
            $data['refId'] = trim($this->refId);
        }

        return $data;
    }
}
