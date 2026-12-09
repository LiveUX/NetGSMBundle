<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\DecimalParser;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Single-line account balance summary returned by `GET /balance?stip=2`.
 */
final readonly class BalanceSummaryResponse
{
    public function __construct(
        public string $code,
        public ?string $balanceRaw,
        public ?float $balanceNumeric,
        public ?string $type,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $raw = PayloadCaster::toNullableString($data['balance'] ?? null);

        return new self(
            code: PayloadCaster::toString($data['code'] ?? null, '00'),
            balanceRaw: $raw,
            balanceNumeric: DecimalParser::parseNullableFloat($raw),
            type: PayloadCaster::toNullableString($data['type'] ?? null),
        );
    }

    /**
     * Indicates whether the summary reports SMS unit count (`type === 'AdetSMS'`) instead of TRY credit.
     */
    public function isSmsUnit(): bool
    {
        return $this->type === 'AdetSMS';
    }

    /**
     * Indicates a postpaid account summary (`balance === "0"` without `type`).
     */
    public function isPostpaid(): bool
    {
        return $this->balanceRaw === '0' && $this->type === null;
    }
}
