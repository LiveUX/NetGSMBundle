<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Paginated or single-number blacklist lookup returned by `GET /blacklist`.
 */
final readonly class BlacklistResponse
{
    /**
     * @param list<string> $numbers
     */
    public function __construct(
        public int $count,
        public ?int $page,
        public ?string $number,
        public array $numbers,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $numbers = PayloadCaster::toStringList($data['numbers'] ?? null);

        return new self(
            count: PayloadCaster::toInt($data['count'] ?? null, count($numbers)),
            page: PayloadCaster::toNullableInt($data['page'] ?? null),
            number: PayloadCaster::toNullableString($data['number'] ?? null),
            numbers: $numbers,
        );
    }
}
