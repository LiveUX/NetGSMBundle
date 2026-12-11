<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Config;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\VarDumperRedactor;
use SensitiveParameter;

/**
 * Immutable root configuration holder for all configured Netgsm accounts and global bundle options.
 */
final readonly class NetgsmConfig implements AccountConfigProviderInterface, WebhookSecurityConfigProviderInterface
{
    public const int DEFAULT_MAX_WEBHOOK_PAYLOAD_BYTES = 1_048_576; // 1 MB

    public string $defaultAccount;

    /** @var array<string, AccountConfig> */
    public array $accounts;

    public ?string $reportWebhookHeader;
    public ?string $inboxWebhookHeader;
    public ?string $whatsappWebhookHeader;
    public ?string $voiceWebhookHeader;
    public ?string $iysWebhookHeader;

    /** @var list<string> */
    public array $webhookTrustedIps;

    public int $maxWebhookPayloadBytes;

    /**
     * @param array<int|string, AccountConfig> $accounts
     * @param list<string>                     $webhookTrustedIps
     */
    public function __construct(
        string $defaultAccount,
        #[SensitiveParameter]
        array $accounts,
        public bool $profilerEnabled = false,
        public bool $webhooksEnabled = false,
        #[SensitiveParameter]
        ?string $reportWebhookHeader = null,
        #[SensitiveParameter]
        ?string $inboxWebhookHeader = null,
        #[SensitiveParameter]
        ?string $whatsappWebhookHeader = null,
        #[SensitiveParameter]
        ?string $voiceWebhookHeader = null,
        public bool $allowUnauthenticatedWebhooks = false,
        #[SensitiveParameter]
        ?string $iysWebhookHeader = null,
        array $webhookTrustedIps = [],
        int $maxWebhookPayloadBytes = self::DEFAULT_MAX_WEBHOOK_PAYLOAD_BYTES,
    ) {
        VarDumperRedactor::register();

        $normalizedAccounts = self::normalizeAccounts($accounts);
        $firstKey = array_key_first($normalizedAccounts);
        $this->accounts = $normalizedAccounts;
        $this->defaultAccount = PayloadCaster::toTrimmedStringOrNull($defaultAccount)
            ?? ($firstKey !== null ? $firstKey : 'default');
        $this->reportWebhookHeader = PayloadCaster::toTrimmedStringOrNull($reportWebhookHeader);
        $this->inboxWebhookHeader = PayloadCaster::toTrimmedStringOrNull($inboxWebhookHeader);
        $this->whatsappWebhookHeader = PayloadCaster::toTrimmedStringOrNull($whatsappWebhookHeader);
        $this->voiceWebhookHeader = PayloadCaster::toTrimmedStringOrNull($voiceWebhookHeader);
        $this->iysWebhookHeader = PayloadCaster::toTrimmedStringOrNull($iysWebhookHeader);
        $this->webhookTrustedIps = self::normalizeTrustedIps($webhookTrustedIps);
        $this->maxWebhookPayloadBytes = max(1024, $maxWebhookPayloadBytes);
    }

    /**
     * Builds a NetgsmConfig instance from normalized Symfony bundle configuration.
     *
     * @param array<string, mixed> $config
     */
    public static function fromArray(#[SensitiveParameter] array $config): self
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
        $rawTrustedIps = is_array($webhooks['trusted_ips'] ?? null) ? PayloadCaster::toStringList($webhooks['trusted_ips']) : [];

        return new self(
            defaultAccount: $defaultAccount,
            accounts: $accounts,
            profilerEnabled: PayloadCaster::toBool($profiler['enabled'] ?? null, false),
            webhooksEnabled: PayloadCaster::toBool($webhooks['enabled'] ?? null, false),
            reportWebhookHeader: PayloadCaster::toTrimmedStringOrNull($webhooks['report_header'] ?? null),
            inboxWebhookHeader: PayloadCaster::toTrimmedStringOrNull($webhooks['inbox_header'] ?? null),
            whatsappWebhookHeader: PayloadCaster::toTrimmedStringOrNull($webhooks['whatsapp_header'] ?? null),
            voiceWebhookHeader: PayloadCaster::toTrimmedStringOrNull($webhooks['voice_header'] ?? null),
            allowUnauthenticatedWebhooks: PayloadCaster::toBool($webhooks['allow_unauthenticated'] ?? null, false),
            iysWebhookHeader: PayloadCaster::toTrimmedStringOrNull($webhooks['iys_header'] ?? null),
            webhookTrustedIps: $rawTrustedIps,
            maxWebhookPayloadBytes: PayloadCaster::toInt($webhooks['max_payload_bytes'] ?? null, self::DEFAULT_MAX_WEBHOOK_PAYLOAD_BYTES),
        );
    }

    /**
     * Masks webhook secret headers in `var_dump()`, `print_r()`, and Symfony `VarDumper` dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $vars = get_object_vars($this);
        foreach (['reportWebhookHeader', 'inboxWebhookHeader', 'whatsappWebhookHeader', 'voiceWebhookHeader', 'iysWebhookHeader'] as $secretKey) {
            if ($vars[$secretKey] !== null) {
                $vars[$secretKey] = '[REDACTED]';
            }
        }

        return $vars;
    }

    /**
     * Resolves an AccountConfig by name, defaulting to the configured default account.
     *
     * @throws ConfigurationException when the requested account name does not exist
     */
    public function getAccount(?string $name = null): AccountConfig
    {
        $resolvedName = PayloadCaster::toTrimmedStringOrNull($name) ?? $this->defaultAccount;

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

    public function getWebhookTrustedIps(): array
    {
        return $this->webhookTrustedIps;
    }

    public function getMaxWebhookPayloadBytes(): int
    {
        return $this->maxWebhookPayloadBytes;
    }

    /**
     * @param array<int|string, mixed> $accounts
     *
     * @return array<string, AccountConfig>
     */
    private static function normalizeAccounts(#[SensitiveParameter] array $accounts): array
    {
        $normalized = [];
        foreach ($accounts as $key => $account) {
            if (!$account instanceof AccountConfig) {
                throw new ConfigurationException('NetgsmConfig::$accounts entries must be instances of AccountConfig.');
            }
            $accountKey = is_string($key) && trim($key) !== '' ? trim($key) : $account->name;
            $normalized[$accountKey] = $account;
        }

        return $normalized;
    }

    /**
     * @param list<string> $trustedIps
     *
     * @return list<string>
     */
    private static function normalizeTrustedIps(array $trustedIps): array
    {
        $normalized = [];
        foreach ($trustedIps as $entry) {
            $trimmed = trim($entry);
            if ($trimmed === '') {
                continue;
            }
            if (!self::isValidIpOrCidr($trimmed)) {
                throw new ConfigurationException(sprintf('Invalid Netgsm webhook trusted_ips entry "%s": expected a valid IPv4/IPv6 address or CIDR range.', $trimmed));
            }
            $normalized[] = $trimmed;
        }

        return array_values(array_unique($normalized));
    }

    private static function isValidIpOrCidr(string $entry): bool
    {
        if (!str_contains($entry, '/')) {
            return filter_var($entry, \FILTER_VALIDATE_IP) !== false;
        }

        [$ip, $prefix] = explode('/', $entry, 2);
        if ($prefix === '' || !ctype_digit($prefix)) {
            return false;
        }

        $prefixInt = (int) $prefix;
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 32;
        }
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 128;
        }

        return false;
    }
}
