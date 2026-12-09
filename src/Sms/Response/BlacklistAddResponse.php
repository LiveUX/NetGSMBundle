<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Response returned by `POST /blacklist` after adding numbers to the account blacklist.
 */
final readonly class BlacklistAddResponse
{
    /**
     * @param list<string> $addedNumbers
     * @param list<string> $existingNumbers
     */
    public function __construct(
        public int $added,
        public int $existing,
        public array $addedNumbers,
        public array $existingNumbers,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $addedNumbers = PayloadCaster::toStringList($data['addedNumbers'] ?? null);
        $existingNumbers = PayloadCaster::toStringList($data['existingNumbers'] ?? null);

        return new self(
            added: PayloadCaster::toInt($data['added'] ?? null, count($addedNumbers)),
            existing: PayloadCaster::toInt($data['existing'] ?? null, count($existingNumbers)),
            addedNumbers: $addedNumbers,
            existingNumbers: $existingNumbers,
        );
    }
}
