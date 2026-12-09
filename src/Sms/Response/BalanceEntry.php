<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\DecimalParser;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Single remaining package, campaign, or credit entry returned by `GET /balance?stip=1|3`.
 */
final readonly class BalanceEntry
{
    public function __construct(
        public string $amountRaw,
        public ?float $amountNumeric,
        public string $balanceName,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $raw = $data['amount'] ?? '';
        $amountRaw = (is_string($raw) || is_int($raw) || is_float($raw)) ? (string) $raw : '';

        return new self(
            amountRaw: $amountRaw,
            amountNumeric: DecimalParser::parseNullableFloat($raw),
            balanceName: PayloadCaster::toString($data['balance_name'] ?? null),
        );
    }

    public function isCreditBalance(): bool
    {
        return self::normalizeName($this->balanceName) === 'kredi bakiye';
    }

    /**
     * Normalizes Turkish uppercase dotted `İ` before lowercasing so `'KREDİ BAKİYE'` matches `'kredi bakiye'`
     * without leaving behind Unicode combining dot above (`U+0307`).
     */
    public static function normalizeName(string $name): string
    {
        return str_replace("\u{0307}", '', mb_strtolower(str_replace('İ', 'i', trim($name)), 'UTF-8'));
    }
}
