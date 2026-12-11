<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\VarDumperRedactor;
use SensitiveParameter;

/**
 * Request payload for `POST /messages/template` (approved utility, marketing, or authentication/OTP templates).
 */
final readonly class SendWhatsAppTemplateRequest
{
    public string $to;

    public string $template;

    public string $language;

    /** @var list<array<string, mixed>> */
    public array $components;

    /**
     * @param list<array<string, mixed>> $components Optional Meta template components (`body`, `header`, `button`)
     */
    public function __construct(
        string $to,
        string $template,
        string $language = 'tr',
        #[SensitiveParameter]
        array $components = [],
        public ?string $from = null,
    ) {
        VarDumperRedactor::register();

        $trimmedTo = trim($to);
        $trimmedTemplate = trim($template);
        $trimmedLanguage = trim($language);

        if ($trimmedTo === '' || $trimmedTemplate === '' || $trimmedLanguage === '') {
            throw new ConfigurationException('SendWhatsAppTemplateRequest requires non-empty "to", "template", and "language".');
        }

        $normalizedComponents = array_is_list($components) ? $components : array_values($components);
        foreach ($normalizedComponents as $component) {
            /* @phpstan-ignore function.alreadyNarrowedType */
            if (!is_array($component) || $component === [] || array_is_list($component)) {
                throw new ConfigurationException('SendWhatsAppTemplateRequest components must be non-empty associative arrays.');
            }
        }

        $this->to = $trimmedTo;
        $this->template = $trimmedTemplate;
        $this->language = $trimmedLanguage;
        $this->components = $normalizedComponents;
    }

    /**
     * Masks template parameter values (e.g. authentication OTP codes) in debug/profiler dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $redactedComponents = [];
        foreach ($this->components as $component) {
            $copy = $component;
            if (is_array($copy['parameters'] ?? null)) {
                $safeParams = [];
                foreach ($copy['parameters'] as $param) {
                    if (is_array($param) && array_key_exists('text', $param)) {
                        $param['text'] = '[REDACTED]';
                    }
                    $safeParams[] = $param;
                }
                $copy['parameters'] = $safeParams;
            }
            $redactedComponents[] = $copy;
        }

        return [
            'to' => $this->to,
            'template' => $this->template,
            'language' => $this->language,
            'components' => $redactedComponents,
            'from' => $this->from,
        ];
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
            $payload['components'] = $this->components;
        }

        $from = PayloadCaster::toTrimmedStringOrNull($this->from) ?? $account->whatsappFrom;
        if ($from !== null) {
            $payload['from'] = $from;
        }

        return $payload;
    }
}
