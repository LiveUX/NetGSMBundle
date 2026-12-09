<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Iys\Request;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Iys\Enum\IysPath;

/**
 * Request payload for `POST /iys/v1/webhooks` (creates or updates the brand's IYS notification URL).
 */
final readonly class SaveIysWebhookRequest
{
    private const int MAX_BRAND_CODE = 2147483647;

    public string $webhookUrl;

    public function __construct(
        string $webhookUrl,
        public ?int $brandCode = null,
        public ?IysPath $path = null,
        public ?string $requestId = null,
    ) {
        $trimmedUrl = trim($webhookUrl);
        $scheme = strtolower((string) parse_url($trimmedUrl, \PHP_URL_SCHEME));
        if ($trimmedUrl === '' || filter_var($trimmedUrl, \FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
            throw new ConfigurationException(sprintf('SaveIysWebhookRequest webhookUrl "%s" must be a valid http(s) URL.', $webhookUrl));
        }

        if ($brandCode !== null && ($brandCode <= 0 || $brandCode > self::MAX_BRAND_CODE)) {
            throw new ConfigurationException(sprintf('SaveIysWebhookRequest brandCode must be between 1 and %d.', self::MAX_BRAND_CODE));
        }

        $this->webhookUrl = $trimmedUrl;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConfigurationException when brandCode is missing or out of range
     */
    public function toArray(AccountConfig $account): array
    {
        $brandCode = $this->brandCode ?? $account->iysBrandCode;
        if ($brandCode === null || $brandCode <= 0 || $brandCode > self::MAX_BRAND_CODE) {
            throw new ConfigurationException(sprintf('IYS brandCode is required (1..%d) for POST /webhooks and account "%s" has no valid iys_brand_code configured.', self::MAX_BRAND_CODE, $account->name));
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
