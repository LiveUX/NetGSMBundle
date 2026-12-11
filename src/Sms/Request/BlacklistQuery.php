<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\PhoneNumberNormalizer;

/**
 * Query parameters for `GET /blacklist` (paginated blacklist listing or single/multi-number lookup up to 100 numbers).
 */
final readonly class BlacklistQuery
{
    public const int MAX_LOOKUP_NUMBERS = 100;

    public int $page;

    public int $pageTotal;

    public ?string $number;

    /**
     * @param string|list<string>|null $number Single number, comma-separated numbers, or list of up to 100 domestic numbers (`null` for paginated listing)
     */
    public function __construct(
        int $page = 0,
        int $pageTotal = 200,
        string|array|null $number = null,
        public bool $normalizeNumber = true,
    ) {
        $this->page = max(0, $page);
        $this->pageTotal = max(1, min(1000, $pageTotal));
        $this->number = self::normalizeLookupNumbers($number, $normalizeNumber);
    }

    /**
     * @return array<string, mixed>
     */
    public function toQueryArray(): array
    {
        if ($this->number !== null) {
            return ['number' => $this->number];
        }

        return [
            'page' => $this->page,
            'pageTotal' => $this->pageTotal,
        ];
    }

    /**
     * @param string|list<string>|null $number
     */
    private static function normalizeLookupNumbers(string|array|null $number, bool $normalize): ?string
    {
        if ($number === null) {
            return null;
        }

        $rawItems = is_array($number) ? $number : explode(',', $number);
        $normalized = [];

        foreach ($rawItems as $item) {
            /* @phpstan-ignore function.alreadyNarrowedType */
            if (!is_string($item)) {
                throw new ConfigurationException('BlacklistQuery number list must contain only strings.');
            }
            if (is_array($number) && trim($item) === '') {
                throw new ConfigurationException('BlacklistQuery number list cannot contain empty phone numbers.');
            }
            if (!str_contains($item, ',')) {
                $trimmed = trim($item);
                if ($trimmed !== '') {
                    $normalized[] = $normalize ? PhoneNumberNormalizer::toBlacklistNumber($trimmed) : $trimmed;
                }
                continue;
            }
            foreach (explode(',', $item) as $part) {
                $trimmed = trim($part);
                if ($trimmed === '') {
                    continue;
                }
                $normalized[] = $normalize ? PhoneNumberNormalizer::toBlacklistNumber($trimmed) : $trimmed;
            }
        }

        if ($normalized === []) {
            throw new ConfigurationException('BlacklistQuery number filter cannot be empty when specified; pass null to list the paginated blacklist.');
        }

        if (count($normalized) > self::MAX_LOOKUP_NUMBERS) {
            throw new ConfigurationException(sprintf('Netgsm GET /blacklist accepts at most %d numbers per lookup.', self::MAX_LOOKUP_NUMBERS));
        }

        return implode(',', $normalized);
    }
}
