<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\PhoneNumberNormalizer;

/**
 * Single recipient entry rendered from a registered Netgsm SMS template (`POST /send/template`).
 */
final readonly class TemplateMessageItem
{
    public string $recipient;

    /**
     * @param int                                      $templateId         Netgsm template ID from `GET /templates`
     * @param string                                   $recipient          Recipient phone number
     * @param array<int|string, string|int|float|bool> $params             Placeholder values matching `${paramName}` in template content (serialized as strings per SMS v3 schema)
     * @param bool                                     $normalizeRecipient Set to false to preserve raw recipient format
     */
    public function __construct(
        public int $templateId,
        string $recipient,
        public array $params = [],
        public bool $normalizeRecipient = true,
    ) {
        if ($templateId < 1) {
            throw new ConfigurationException('Netgsm templateId must be a positive integer.');
        }

        foreach (array_keys($params) as $key) {
            if (trim((string) $key) === '') {
                throw new ConfigurationException('TemplateMessageItem params keys cannot be empty.');
            }
        }

        if ($normalizeRecipient) {
            $this->recipient = PhoneNumberNormalizer::toSmsRecipient($recipient);
        } else {
            $trimmedRecipient = trim($recipient);
            if ($trimmedRecipient === '') {
                throw new ConfigurationException('TemplateMessageItem recipient phone number cannot be empty.');
            }
            $this->recipient = $trimmedRecipient;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'templateId' => $this->templateId,
            'recipient' => $this->recipient,
        ];

        if ($this->params !== []) {
            $normalizedParams = [];
            foreach ($this->params as $key => $value) {
                $normalizedParams[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
            $data['params'] = array_is_list($normalizedParams) ? (object) $normalizedParams : $normalizedParams;
        }

        return $data;
    }
}
