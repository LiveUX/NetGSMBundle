<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\WhatsApp\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * WhatsApp Business profile settings returned by `GET /profile/setting`.
 */
final readonly class WhatsAppBusinessProfile
{
    /**
     * @param list<string> $websites
     */
    public function __construct(
        public string $about,
        public string $description,
        public string $email,
        public string $address,
        public string $vertical,
        public array $websites,
        public string $profilePictureUrl,
        public string $messagingProduct,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            about: PayloadCaster::toString($data['about'] ?? null),
            description: PayloadCaster::toString($data['description'] ?? null),
            email: PayloadCaster::toString($data['email'] ?? null),
            address: PayloadCaster::toString($data['address'] ?? null),
            vertical: PayloadCaster::toString($data['vertical'] ?? null),
            websites: PayloadCaster::toStringList($data['websites'] ?? null),
            profilePictureUrl: PayloadCaster::toString($data['profile_picture_url'] ?? null),
            messagingProduct: PayloadCaster::toString($data['messaging_product'] ?? null, 'whatsapp'),
        );
    }
}
