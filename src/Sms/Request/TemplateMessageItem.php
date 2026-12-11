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

    /** @var array<int|string, string> */
    public array $params;

    /**
     * @param int                                      $templateId         Netgsm template ID from `GET /templates`
     * @param string                                   $recipient          Recipient phone number
     * @param array<int|string, string|int|float|bool> $params             Placeholder values matching `${paramName}` in template content (serialized as strings per SMS v3 schema)
     * @param bool                                     $normalizeRecipient Set to false to preserve raw recipient format
     */
    public function __construct(
        public int $templateId,
        string $recipient,
        array $params = [],
        public bool $normalizeRecipient = true,
    ) {
        if ($templateId < 1) {
            throw new ConfigurationException('Netgsm templateId must be a positive integer.');
        }

        $normalizedParams = [];
        foreach ($params as $key => $val) {
            $trimmedKey = is_int($key) ? $key : trim((string) $key);
            if ($trimmedKey === '') {
                throw new ConfigurationException('TemplateMessageItem params keys cannot be empty.');
            }
            /* @phpstan-ignore function.alreadyNarrowedType */
            if (!is_scalar($val)) {
                throw new ConfigurationException('TemplateMessageItem params values must be scalar (string, int, float, or bool).');
            }
            if (is_float($val) && !is_finite($val)) {
                throw new ConfigurationException('TemplateMessageItem params cannot contain non-finite float values (INF or NAN).');
            }
            $normalizedParams[$trimmedKey] = is_bool($val) ? ($val ? 'true' : 'false') : (string) $val;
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

        $this->params = $normalizedParams;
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
            $data['params'] = array_is_list($this->params) ? (object) $this->params : $this->params;
        }

        return $data;
    }
}
