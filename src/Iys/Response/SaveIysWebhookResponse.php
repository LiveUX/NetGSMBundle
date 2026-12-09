<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Response returned by `POST /iys/v1/webhooks`.
 */
final readonly class SaveIysWebhookResponse
{
    public function __construct(
        public ?string $uid,
        public bool $success,
        public int $errorCode,
        public string $message,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $inner = is_array($data['data'] ?? null) ? $data['data'] : [];

        return new self(
            uid: PayloadCaster::toNullableString($inner['uid'] ?? null),
            success: PayloadCaster::toBool($data['success'] ?? null, true),
            errorCode: PayloadCaster::toInt($data['errorCode'] ?? null),
            message: PayloadCaster::toString($data['message'] ?? null, 'success'),
        );
    }
}
