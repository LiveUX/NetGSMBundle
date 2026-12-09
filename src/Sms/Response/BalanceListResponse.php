<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

/**
 * Remaining asset list returned by `GET /balance` when `stip=1` (assets) or `stip=3` (assets + credit).
 */
final readonly class BalanceListResponse
{
    /**
     * @param list<BalanceEntry> $entries
     */
    public function __construct(
        public array $entries,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $entries = [];
        if (is_array($data['balance'] ?? null)) {
            foreach ($data['balance'] as $row) {
                if (is_array($row)) {
                    $entries[] = BalanceEntry::fromArray($row);
                }
            }
        }

        return new self(entries: $entries);
    }

    /**
     * Finds the first balance entry matching a given asset name (case-insensitive, Turkish-aware).
     */
    public function findByName(string $name): ?BalanceEntry
    {
        $needle = BalanceEntry::normalizeName($name);
        foreach ($this->entries as $entry) {
            if (BalanceEntry::normalizeName($entry->balanceName) === $needle) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Returns the parsed TRY credit balance when `stip=3` was requested, or `null` if absent.
     */
    public function getCreditAmount(): ?float
    {
        foreach ($this->entries as $entry) {
            if ($entry->isCreditBalance()) {
                return $entry->amountNumeric;
            }
        }

        return null;
    }
}
