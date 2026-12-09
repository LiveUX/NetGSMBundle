<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Response returned by `POST /iys/v1/consents`.
 */
final readonly class SaveConsentsResponse
{
    /**
     * @param list<RejectedConsent> $rejectedItems
     */
    public function __construct(
        public ?string $uid,
        public array $rejectedItems,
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
        $rejected = [];
        if (is_array($inner['erroritem'] ?? null)) {
            foreach ($inner['erroritem'] as $item) {
                if (is_array($item)) {
                    $rejected[] = RejectedConsent::fromArray($item);
                }
            }
        }

        return new self(
            uid: PayloadCaster::toNullableString($inner['uid'] ?? null),
            rejectedItems: $rejected,
            success: PayloadCaster::toBool($data['success'] ?? null, true),
            errorCode: PayloadCaster::toInt($data['errorCode'] ?? null),
            message: PayloadCaster::toString($data['message'] ?? null, 'success'),
        );
    }

    public function hasRejections(): bool
    {
        return $this->rejectedItems !== [];
    }
}
