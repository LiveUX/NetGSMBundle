<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Response returned by `DELETE /blacklist` after removing numbers from the account blacklist.
 */
final readonly class BlacklistDeleteResponse
{
    /**
     * @param list<string> $removedNumbers
     * @param list<string> $notFoundNumbers
     */
    public function __construct(
        public int $removed,
        public int $notFound,
        public array $removedNumbers,
        public array $notFoundNumbers,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $removedNumbers = PayloadCaster::toStringList($data['removedNumbers'] ?? null);
        $notFoundNumbers = PayloadCaster::toStringList($data['notFoundNumbers'] ?? null);

        return new self(
            removed: PayloadCaster::toInt($data['removed'] ?? null, count($removedNumbers)),
            notFound: PayloadCaster::toInt($data['notFound'] ?? null, count($notFoundNumbers)),
            removedNumbers: $removedNumbers,
            notFoundNumbers: $notFoundNumbers,
        );
    }
}
