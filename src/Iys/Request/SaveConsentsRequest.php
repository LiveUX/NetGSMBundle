<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Iys\Enum\IysPath;

/**
 * Request payload for `POST /iys/v1/consents` (saves up to 500 consents per call).
 */
final readonly class SaveConsentsRequest
{
    private const int MAX_PERMISSIONS = 500;
    private const int MAX_BRAND_CODE = 2147483647;

    /** @var list<ConsentRecord> */
    public array $permissions;

    /**
     * @param list<ConsentRecord> $permissions
     */
    public function __construct(
        array $permissions,
        public ?int $brandCode = null,
        public ?IysPath $path = null,
        public ?string $refId = null,
        public ?string $requestId = null,
    ) {
        $this->permissions = array_values($permissions);
        if ($this->permissions === []) {
            throw new ConfigurationException('SaveConsentsRequest requires at least one ConsentRecord.');
        }
        if (count($this->permissions) > self::MAX_PERMISSIONS) {
            throw new ConfigurationException(sprintf('SaveConsentsRequest accepts at most %d permissions per call.', self::MAX_PERMISSIONS));
        }
        if ($brandCode !== null && ($brandCode <= 0 || $brandCode > self::MAX_BRAND_CODE)) {
            throw new ConfigurationException(sprintf('SaveConsentsRequest brandCode must be between 1 and %d.', self::MAX_BRAND_CODE));
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConfigurationException when brandCode is missing or invalid
     */
    public function toArray(AccountConfig $account): array
    {
        $brandCode = $this->brandCode ?? $account->iysBrandCode;
        if ($brandCode === null || $brandCode <= 0 || $brandCode > self::MAX_BRAND_CODE) {
            throw new ConfigurationException(sprintf('Valid IYS brandCode (1..%d) is required for POST /consents and account "%s" has no valid iys_brand_code configured.', self::MAX_BRAND_CODE, $account->name));
        }

        $payload = [
            'brandCode' => $brandCode,
            'permissions' => array_map(static fn (ConsentRecord $record): array => $record->toArray(), $this->permissions),
        ];

        if ($this->path !== null) {
            $payload['path'] = $this->path->value;
        }
        if ($this->refId !== null && trim($this->refId) !== '') {
            $payload['refId'] = trim($this->refId);
        }

        return $payload;
    }
}
