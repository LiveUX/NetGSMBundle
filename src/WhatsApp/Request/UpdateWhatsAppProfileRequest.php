<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\UrlValidator;

/**
 * Partial update payload for `POST /profile/setting` (only non-null fields are transmitted).
 */
final readonly class UpdateWhatsAppProfileRequest
{
    public ?string $email;

    /** @var list<string>|null */
    public ?array $websites;

    /**
     * @param list<string>|null $websites
     */
    public function __construct(
        public ?string $about = null,
        public ?string $description = null,
        ?string $email = null,
        public ?string $address = null,
        ?array $websites = null,
        public ?string $industry = null,
    ) {
        if ($about === null && $description === null && $email === null && $address === null && $websites === null && $industry === null) {
            throw new ConfigurationException('UpdateWhatsAppProfileRequest requires at least one non-null field to update.');
        }

        $normalizedEmail = null;
        if ($email !== null) {
            $trimmedEmail = trim($email);
            if ($trimmedEmail !== '' && filter_var($trimmedEmail, \FILTER_VALIDATE_EMAIL) === false) {
                throw new ConfigurationException(sprintf('UpdateWhatsAppProfileRequest email "%s" is not a valid email address.', $email));
            }
            $normalizedEmail = $trimmedEmail;
        }

        $normalizedWebsites = null;
        if ($websites !== null) {
            if (count($websites) > 2) {
                throw new ConfigurationException('UpdateWhatsAppProfileRequest accepts at most 2 website URLs.');
            }
            $normalizedWebsites = [];
            foreach ($websites as $website) {
                /* @phpstan-ignore function.alreadyNarrowedType */
                if (!is_string($website)) {
                    throw new ConfigurationException('UpdateWhatsAppProfileRequest websites must contain only URL strings.');
                }
                $normalizedWebsites[] = UrlValidator::assertPublicHttpUrl($website, 'UpdateWhatsAppProfileRequest website', forbidFragment: false);
            }
        }

        $this->email = $normalizedEmail;
        $this->websites = $normalizedWebsites;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [];

        if ($this->about !== null) {
            $payload['about'] = $this->about;
        }
        if ($this->description !== null) {
            $payload['description'] = $this->description;
        }
        if ($this->email !== null) {
            $payload['email'] = $this->email;
        }
        if ($this->address !== null) {
            $payload['address'] = $this->address;
        }
        if ($this->websites !== null) {
            $payload['websites'] = $this->websites;
        }
        if ($this->industry !== null) {
            $payload['industry'] = $this->industry;
        }

        return $payload;
    }
}
