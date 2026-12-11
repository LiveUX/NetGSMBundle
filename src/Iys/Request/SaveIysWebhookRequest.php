<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Iys\Enum\IysPath;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use LiveUX\NetgsmBundle\Util\UrlValidator;
use LiveUX\NetgsmBundle\Util\VarDumperRedactor;
use SensitiveParameter;

/**
 * Request payload for `POST /iys/v1/webhooks` (creates or updates the brand's IYS notification URL).
 */
final readonly class SaveIysWebhookRequest
{
    public string $webhookUrl;

    public function __construct(
        #[SensitiveParameter]
        string $webhookUrl,
        public ?int $brandCode = null,
        public ?IysPath $path = null,
        public ?string $requestId = null,
    ) {
        VarDumperRedactor::register();
        $trimmedUrl = UrlValidator::assertPublicHttpUrl($webhookUrl, 'SaveIysWebhookRequest webhookUrl');

        if ($brandCode !== null && ($brandCode <= 0 || $brandCode > AccountConfig::MAX_IYS_BRAND_CODE)) {
            throw new ConfigurationException(sprintf('SaveIysWebhookRequest brandCode must be between 1 and %d.', AccountConfig::MAX_IYS_BRAND_CODE));
        }

        $this->webhookUrl = $trimmedUrl;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'webhookUrl' => SecretRedactor::redactUrlQuery($this->webhookUrl),
            'brandCode' => $this->brandCode,
            'path' => $this->path,
            'requestId' => $this->requestId,
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConfigurationException when brandCode is missing or out of range
     */
    public function toArray(AccountConfig $account): array
    {
        $brandCode = $this->brandCode ?? $account->iysBrandCode;
        if ($brandCode === null || $brandCode <= 0 || $brandCode > AccountConfig::MAX_IYS_BRAND_CODE) {
            throw new ConfigurationException(sprintf('IYS brandCode is required (1..%d) for POST /webhooks and account "%s" has no valid iys_brand_code configured.', AccountConfig::MAX_IYS_BRAND_CODE, $account->name));
        }

        $payload = [
            'brandCode' => $brandCode,
            'webhookUrl' => $this->webhookUrl,
        ];

        if ($this->path !== null) {
            $payload['path'] = $this->path->value;
        }

        return $payload;
    }
}
