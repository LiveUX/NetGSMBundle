<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Iys\Enum\IysPath;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Request payload for `POST /iys/v1/consents` (saves up to 500 consents per call).
 */
final readonly class SaveConsentsRequest
{
    private const int MAX_PERMISSIONS = 500;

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
        if ($permissions === []) {
            throw new ConfigurationException('SaveConsentsRequest requires at least one ConsentRecord.');
        }
        if (count($permissions) > self::MAX_PERMISSIONS) {
            throw new ConfigurationException(sprintf('SaveConsentsRequest accepts at most %d permissions per call.', self::MAX_PERMISSIONS));
        }

        $normalizedPermissions = array_is_list($permissions) ? $permissions : array_values($permissions);
        foreach ($normalizedPermissions as $record) {
            /* @phpstan-ignore instanceof.alwaysTrue */
            if (!$record instanceof ConsentRecord) {
                throw new ConfigurationException('SaveConsentsRequest permissions must contain only ConsentRecord instances.');
            }
        }

        if ($brandCode !== null && ($brandCode <= 0 || $brandCode > AccountConfig::MAX_IYS_BRAND_CODE)) {
            throw new ConfigurationException(sprintf('SaveConsentsRequest brandCode must be between 1 and %d.', AccountConfig::MAX_IYS_BRAND_CODE));
        }

        $this->permissions = $normalizedPermissions;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConfigurationException when brandCode is missing or invalid
     */
    public function toArray(AccountConfig $account): array
    {
        $brandCode = $this->brandCode ?? $account->iysBrandCode;
        if ($brandCode === null || $brandCode <= 0 || $brandCode > AccountConfig::MAX_IYS_BRAND_CODE) {
            throw new ConfigurationException(sprintf('Valid IYS brandCode (1..%d) is required for POST /consents and account "%s" has no valid iys_brand_code configured.', AccountConfig::MAX_IYS_BRAND_CODE, $account->name));
        }

        $serializedPermissions = [];
        foreach ($this->permissions as $record) {
            $serializedPermissions[] = $record->toArray();
        }

        $payload = [
            'brandCode' => $brandCode,
            'permissions' => $serializedPermissions,
        ];

        if ($this->path !== null) {
            $payload['path'] = $this->path->value;
        }
        $refId = PayloadCaster::toTrimmedStringOrNull($this->refId);
        if ($refId !== null) {
            $payload['refId'] = $refId;
        }

        return $payload;
    }
}
