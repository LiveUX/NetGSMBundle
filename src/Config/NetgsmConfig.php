<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Config;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Immutable root configuration holder for all configured Netgsm accounts and global bundle options.
 */
final readonly class NetgsmConfig implements AccountConfigProviderInterface, WebhookConfigProviderInterface
{
    /**
     * @param array<string, AccountConfig> $accounts
     */
    public function __construct(
        public string $defaultAccount,
        public array $accounts,
        public bool $profilerEnabled = false,
        public bool $webhooksEnabled = false,
        public ?string $reportWebhookHeader = null,
        public ?string $inboxWebhookHeader = null,
        public ?string $whatsappWebhookHeader = null,
        public ?string $voiceWebhookHeader = null,
        public bool $allowUnauthenticatedWebhooks = false,
        public ?string $iysWebhookHeader = null,
    ) {
    }

    /**
     * Builds a NetgsmConfig instance from normalized Symfony bundle configuration.
     *
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $rawAccounts = is_array($config['accounts'] ?? null) ? $config['accounts'] : [];
        $accounts = [];

        foreach ($rawAccounts as $accountName => $accountData) {
            if (!is_array($accountData)) {
                continue;
            }
            $normalizedName = trim((string) $accountName);
            if ($normalizedName === '') {
                continue;
            }
            $accounts[$normalizedName] = AccountConfig::fromArray($normalizedName, $accountData);
        }

        $firstAccountKey = array_key_first($accounts);
        $defaultAccount = is_scalar($config['default_account'] ?? null) && trim((string) $config['default_account']) !== ''
            ? trim((string) $config['default_account'])
            : ($firstAccountKey !== null ? (string) $firstAccountKey : 'default');

        $profiler = is_array($config['profiler'] ?? null) ? $config['profiler'] : [];
        $webhooks = is_array($config['webhooks'] ?? null) ? $config['webhooks'] : [];

        return new self(
            defaultAccount: $defaultAccount,
            accounts: $accounts,
            profilerEnabled: PayloadCaster::toBool($profiler['enabled'] ?? null, false),
            webhooksEnabled: PayloadCaster::toBool($webhooks['enabled'] ?? null, false),
            reportWebhookHeader: self::nullableString($webhooks['report_header'] ?? null),
            inboxWebhookHeader: self::nullableString($webhooks['inbox_header'] ?? null),
            whatsappWebhookHeader: self::nullableString($webhooks['whatsapp_header'] ?? null),
            voiceWebhookHeader: self::nullableString($webhooks['voice_header'] ?? null),
            allowUnauthenticatedWebhooks: PayloadCaster::toBool($webhooks['allow_unauthenticated'] ?? null, false),
            iysWebhookHeader: self::nullableString($webhooks['iys_header'] ?? null),
        );
    }

    /**
     * Resolves an AccountConfig by name, defaulting to the configured default account.
     *
     * @throws ConfigurationException when the requested account name does not exist
     */
    public function getAccount(?string $name = null): AccountConfig
    {
        $resolvedName = $name !== null && trim($name) !== '' ? trim($name) : $this->defaultAccount;

        if (!isset($this->accounts[$resolvedName])) {
            $available = $this->accounts === [] ? 'none' : implode(', ', array_keys($this->accounts));

            throw new ConfigurationException(sprintf('Netgsm account "%s" is not configured. Available accounts: %s.', $resolvedName, $available));
        }

        return $this->accounts[$resolvedName];
    }

    /**
     * Checks whether an account profile with the given name is defined.
     */
    public function hasAccount(string $name): bool
    {
        $trimmed = trim($name);

        return $trimmed !== '' && isset($this->accounts[$trimmed]);
    }

    public function getDefaultAccountName(): string
    {
        return $this->defaultAccount;
    }

    /**
     * Returns all configured account profile names.
     *
     * @return list<string>
     */
    public function getAccountNames(): array
    {
        return array_map('strval', array_keys($this->accounts));
    }

    public function isWebhooksEnabled(): bool
    {
        return $this->webhooksEnabled;
    }

    public function isUnauthenticatedWebhooksAllowed(): bool
    {
        return $this->allowUnauthenticatedWebhooks;
    }

    public function getReportWebhookHeader(): ?string
    {
        return $this->reportWebhookHeader;
    }

    public function getInboxWebhookHeader(): ?string
    {
        return $this->inboxWebhookHeader;
    }

    public function getWhatsappWebhookHeader(): ?string
    {
        return $this->whatsappWebhookHeader;
    }

    public function getVoiceWebhookHeader(): ?string
    {
        return $this->voiceWebhookHeader;
    }

    public function getIysWebhookHeader(): ?string
    {
        return $this->iysWebhookHeader;
    }

    private static function nullableString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
