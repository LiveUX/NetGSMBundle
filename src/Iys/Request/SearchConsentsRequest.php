<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Iys\Enum\IysPath;

/**
 * Query payload for `GET /iys/v1/consents` (supports both single and bulk lookups up to 1,000 items).
 */
final readonly class SearchConsentsRequest
{
    private const int MAX_ITEMS = 1000;
    private const int MAX_BRAND_CODE = 2147483647;

    /** @var list<ConsentQueryItem> */
    public array $items;

    /**
     * @param array<int|string, ConsentQueryItem> $items     One (single query) or up to 1,000 items (bulk deepObject query)
     * @param int|null                            $brandCode IYS brand code (falls back to account `iys_brand_code`)
     */
    public function __construct(
        array $items,
        public ?int $brandCode = null,
        public ?IysPath $path = null,
        public ?string $refId = null,
        public ?string $requestId = null,
    ) {
        $this->items = array_values($items);
        if ($this->items === []) {
            throw new ConfigurationException('SearchConsentsRequest requires at least one ConsentQueryItem.');
        }
        if (count($this->items) > self::MAX_ITEMS) {
            throw new ConfigurationException(sprintf('SearchConsentsRequest accepts at most %d items per call.', self::MAX_ITEMS));
        }
        if ($brandCode !== null && ($brandCode <= 0 || $brandCode > self::MAX_BRAND_CODE)) {
            throw new ConfigurationException(sprintf('SearchConsentsRequest brandCode must be between 1 and %d.', self::MAX_BRAND_CODE));
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConfigurationException when brandCode is missing/invalid or items is empty
     */
    public function toQueryArray(AccountConfig $account): array
    {
        $brandCode = $this->brandCode ?? $account->iysBrandCode;
        if ($brandCode === null || $brandCode <= 0 || $brandCode > self::MAX_BRAND_CODE) {
            throw new ConfigurationException(sprintf('Valid IYS brandCode (1..%d) is required for GET /consents and account "%s" has no valid iys_brand_code configured.', self::MAX_BRAND_CODE, $account->name));
        }

        $query = ['brandCode' => $brandCode];

        if ($this->path !== null) {
            $query['path'] = $this->path->value;
        }
        if ($this->refId !== null && trim($this->refId) !== '') {
            $query['refId'] = trim($this->refId);
        }

        if (count($this->items) === 1) {
            $single = $this->items[0]->toArray();
            $query['recipient'] = $single['recipient'];
            $query['recipientType'] = $single['recipientType'];
            $query['type'] = $single['type'];
            if (isset($single['refId']) && !isset($query['refId'])) {
                $query['refId'] = $single['refId'];
            }

            return $query;
        }

        $query['data'] = array_map(static fn (ConsentQueryItem $item): array => $item->toArray(), $this->items);

        return $query;
    }
}
