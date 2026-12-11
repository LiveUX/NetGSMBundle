<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppTemplateCategory;

/**
 * Request payload for `POST /template/create`.
 */
final readonly class CreateWhatsAppTemplateRequest
{
    public string $name;

    public string $language;

    /** @var list<array<string, mixed>> */
    public array $components;

    /**
     * @param list<array<string, mixed>> $components Meta WhatsApp template component definitions
     */
    public function __construct(
        string $name,
        public WhatsAppTemplateCategory $category,
        string $language,
        array $components,
    ) {
        $trimmedName = trim($name);
        if (preg_match('/^[a-z0-9_]{1,512}\z/', $trimmedName) !== 1) {
            throw new ConfigurationException('WhatsApp template name must match /^[a-z0-9_]{1,512}$/ (lowercase letters, digits, and underscores only).');
        }

        $trimmedLanguage = trim($language);
        if ($trimmedLanguage === '') {
            throw new ConfigurationException('CreateWhatsAppTemplateRequest language cannot be empty.');
        }

        $normalizedComponents = array_is_list($components) ? $components : array_values($components);
        if ($normalizedComponents === []) {
            throw new ConfigurationException('CreateWhatsAppTemplateRequest requires at least one component definition.');
        }
        foreach ($normalizedComponents as $component) {
            /* @phpstan-ignore function.alreadyNarrowedType */
            if (!is_array($component) || $component === [] || array_is_list($component)) {
                throw new ConfigurationException('CreateWhatsAppTemplateRequest components must be non-empty associative arrays.');
            }
        }

        $this->name = $trimmedName;
        $this->language = $trimmedLanguage;
        $this->components = $normalizedComponents;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'template' => [
                'name' => $this->name,
                'category' => $this->category->value,
                'language' => $this->language,
                'components' => $this->components,
            ],
        ];
    }
}
