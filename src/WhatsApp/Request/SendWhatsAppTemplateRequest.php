<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;

/**
 * Request payload for `POST /messages/template` (approved utility, marketing, or authentication/OTP templates).
 */
final readonly class SendWhatsAppTemplateRequest
{
    public string $to;

    public string $template;

    public string $language;

    /**
     * @param list<array<string, mixed>> $components Optional Meta template components (`body`, `header`, `button`)
     */
    public function __construct(
        string $to,
        string $template,
        string $language = 'tr',
        public array $components = [],
        public ?string $from = null,
    ) {
        $trimmedTo = trim($to);
        $trimmedTemplate = trim($template);
        $trimmedLanguage = trim($language);

        if ($trimmedTo === '' || $trimmedTemplate === '' || $trimmedLanguage === '') {
            throw new ConfigurationException('SendWhatsAppTemplateRequest requires non-empty "to", "template", and "language".');
        }

        $this->to = $trimmedTo;
        $this->template = $trimmedTemplate;
        $this->language = $trimmedLanguage;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(AccountConfig $account): array
    {
        $payload = [
            'to' => $this->to,
            'template' => $this->template,
            'language' => $this->language,
        ];

        if ($this->components !== []) {
            $payload['components'] = array_values($this->components);
        }

        $from = $this->from !== null && trim($this->from) !== '' ? trim($this->from) : $account->whatsappFrom;
        if ($from !== null && trim($from) !== '') {
            $payload['from'] = trim($from);
        }

        return $payload;
    }
}
