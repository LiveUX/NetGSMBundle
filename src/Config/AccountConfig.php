<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Config;

use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Immutable configuration profile for a single Netgsm API account.
 *
 * Supports all official Netgsm APIs from a single profile:
 * - Authorization API v3 & SMS API v3 (Live or Sandbox)
 * - IYS API v1 (Bearer token auth with optional dedicated `iysApiKey` / `iysScope`)
 * - WhatsApp Business API v1 (HTTP Basic Auth)
 * - Voice Message, Fax, and Landline APIs (`api.netgsm.com.tr`)
 */
final readonly class AccountConfig
{
    public const string LIVE_AUTH_BASE_URL = 'https://ext-api.netgsm.com.tr/auth/v3';
    public const string SANDBOX_AUTH_BASE_URL = 'https://ext-sandbox.netgsm.com.tr/auth/v3';
    public const string LIVE_SMS_BASE_URL = 'https://ext-api.netgsm.com.tr/sms/v3';
    public const string SANDBOX_SMS_BASE_URL = 'https://ext-sandbox.netgsm.com.tr/sms/v3';
    public const string LIVE_IYS_BASE_URL = 'https://ext-api.netgsm.com.tr/iys/v1';
    public const string LIVE_WHATSAPP_BASE_URL = 'https://whatsappapi.netgsm.com.tr/v1/netgsm/whatsapp';
    public const string LIVE_LEGACY_BASE_URL = 'https://api.netgsm.com.tr';

    public string $name;
    public ?string $apiKey;
    public ?string $iysApiKey;
    public ?string $username;
    public ?string $password;
    public ?string $accessToken;
    public string $scope;
    public string $iysScope;
    public ?string $defaultSender;
    public ?string $appName;
    public ?string $partnerCode;
    public ?string $authBaseUrl;
    public ?string $smsBaseUrl;
    public float $timeout;
    public int $tokenLeeway;
    public ?string $iysBaseUrl;
    public ?int $iysBrandCode;
    public ?string $whatsappBaseUrl;
    public ?string $whatsappFrom;
    public ?string $legacyBaseUrl;

    public function __construct(
        string $name,
        public bool $sandbox = false,
        ?string $apiKey = null,
        ?string $username = null,
        ?string $password = null,
        ?string $accessToken = null,
        string $scope = 'sms',
        ?string $defaultSender = null,
        public SmsEncoding $defaultEncoding = SmsEncoding::DEFAULT,
        public IysFilter $defaultIysFilter = IysFilter::NONE,
        ?string $appName = null,
        ?string $partnerCode = null,
        public bool $enterpriseOtp = false,
        ?string $authBaseUrl = null,
        ?string $smsBaseUrl = null,
        float $timeout = 15.0,
        int $tokenLeeway = 300,
        ?string $iysBaseUrl = null,
        ?int $iysBrandCode = null,
        ?string $whatsappBaseUrl = null,
        ?string $whatsappFrom = null,
        ?string $legacyBaseUrl = null,
        ?string $iysApiKey = null,
        string $iysScope = 'iys',
    ) {
        if (!is_finite($timeout)) {
            throw new ConfigurationException('Netgsm account timeout must be a finite number.');
        }

        $this->name = trim($name) !== '' ? trim($name) : 'default';
        $this->apiKey = self::nullableString($apiKey);
        $this->iysApiKey = self::nullableString($iysApiKey);
        $this->username = self::nullableString($username);
        $this->password = self::nullablePassword($password);
        $this->accessToken = self::nullableString($accessToken);
        $this->scope = self::nullableString($scope) ?? 'sms';
        $this->iysScope = self::nullableString($iysScope) ?? 'iys';
        $this->defaultSender = self::nullableString($defaultSender);
        $this->appName = self::nullableString($appName);
        $this->partnerCode = self::nullableString($partnerCode);
        $this->authBaseUrl = self::nullableUrl($authBaseUrl, 'auth_base_url');
        $this->smsBaseUrl = self::nullableUrl($smsBaseUrl, 'sms_base_url');
        $this->timeout = max(1.0, $timeout);
        $this->tokenLeeway = max(0, $tokenLeeway);
        $this->iysBaseUrl = self::nullableUrl($iysBaseUrl, 'iys_base_url');
        $this->iysBrandCode = $iysBrandCode !== null && $iysBrandCode > 0 ? $iysBrandCode : null;
        $this->whatsappBaseUrl = self::nullableUrl($whatsappBaseUrl, 'whatsapp_base_url');
        $this->whatsappFrom = self::nullableString($whatsappFrom);
        $this->legacyBaseUrl = self::nullableUrl($legacyBaseUrl, 'legacy_base_url');
    }

    /**
     * Hydrates an AccountConfig instance from normalized Symfony bundle configuration.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(string $name, array $data): self
    {
        $iysBrandCode = PayloadCaster::toNullableInt($data['iys_brand_code'] ?? null);

        $rawEncodingValue = $data['default_encoding'] ?? SmsEncoding::DEFAULT->value;
        if (!is_string($rawEncodingValue)) {
            throw new ConfigurationException(sprintf('Invalid default_encoding for Netgsm account "%s": expected string.', $name));
        }
        $rawEncoding = strtoupper(trim($rawEncodingValue));
        $defaultEncoding = SmsEncoding::tryFrom($rawEncoding);
        if ($defaultEncoding === null) {
            throw new ConfigurationException(sprintf('Invalid default_encoding "%s" for Netgsm account "%s". Allowed: DEFAULT, TURKISH, UNICODE.', $rawEncoding, $name));
        }

        $rawIysFilterValue = $data['default_iys_filter'] ?? IysFilter::NONE->value;
        if (!is_string($rawIysFilterValue)) {
            throw new ConfigurationException(sprintf('Invalid default_iys_filter for Netgsm account "%s": expected string.', $name));
        }
        $rawIysFilter = strtoupper(trim($rawIysFilterValue));
        $defaultIysFilter = IysFilter::tryFrom($rawIysFilter);
        if ($defaultIysFilter === null) {
            throw new ConfigurationException(sprintf('Invalid default_iys_filter "%s" for Netgsm account "%s". Allowed: NONE, BRAND, RETAILER, BRAND_AND_RETAILER.', $rawIysFilter, $name));
        }

        return new self(
            name: $name,
            sandbox: PayloadCaster::toBool($data['sandbox'] ?? null, false),
            apiKey: self::nullableString($data['api_key'] ?? null),
            username: self::nullableString($data['username'] ?? null),
            password: self::nullablePassword($data['password'] ?? null),
            accessToken: self::nullableString($data['access_token'] ?? null),
            scope: self::nullableString($data['scope'] ?? null) ?? 'sms',
            defaultSender: self::nullableString($data['default_sender'] ?? null),
            defaultEncoding: $defaultEncoding,
            defaultIysFilter: $defaultIysFilter,
            appName: self::nullableString($data['app_name'] ?? null),
            partnerCode: self::nullableString($data['partner_code'] ?? null),
            enterpriseOtp: PayloadCaster::toBool($data['enterprise_otp'] ?? null, false),
            authBaseUrl: self::nullableUrl($data['auth_base_url'] ?? null, 'auth_base_url'),
            smsBaseUrl: self::nullableUrl($data['sms_base_url'] ?? null, 'sms_base_url'),
            timeout: max(1.0, self::parseTimeout($data['timeout'] ?? null, $name)),
            tokenLeeway: max(0, PayloadCaster::toInt($data['token_leeway'] ?? null, 300)),
            iysBaseUrl: self::nullableUrl($data['iys_base_url'] ?? null, 'iys_base_url'),
            iysBrandCode: $iysBrandCode !== null && $iysBrandCode > 0 ? $iysBrandCode : null,
            whatsappBaseUrl: self::nullableUrl($data['whatsapp_base_url'] ?? null, 'whatsapp_base_url'),
            whatsappFrom: self::nullableString($data['whatsapp_from'] ?? null),
            legacyBaseUrl: self::nullableUrl($data['legacy_base_url'] ?? null, 'legacy_base_url'),
            iysApiKey: self::nullableString($data['iys_api_key'] ?? null),
            iysScope: self::nullableString($data['iys_scope'] ?? null) ?? 'iys',
        );
    }

    /**
     * Returns the effective Authorization API v3 base URL without a trailing slash.
     */
    public function getEffectiveAuthBaseUrl(): string
    {
        if ($this->authBaseUrl !== null) {
            return $this->authBaseUrl;
        }

        return $this->sandbox ? self::SANDBOX_AUTH_BASE_URL : self::LIVE_AUTH_BASE_URL;
    }

    /**
     * Returns the effective SMS API v3 base URL without a trailing slash.
     */
    public function getEffectiveSmsBaseUrl(): string
    {
        if ($this->smsBaseUrl !== null) {
            return $this->smsBaseUrl;
        }

        return $this->sandbox ? self::SANDBOX_SMS_BASE_URL : self::LIVE_SMS_BASE_URL;
    }

    /**
     * Returns the effective Netgsm IYS API v1 base URL without a trailing slash.
     */
    public function getEffectiveIysBaseUrl(): string
    {
        return $this->iysBaseUrl ?? self::LIVE_IYS_BASE_URL;
    }

    /**
     * Returns the effective Netgsm WhatsApp API v1 base URL without a trailing slash.
     */
    public function getEffectiveWhatsAppBaseUrl(): string
    {
        return $this->whatsappBaseUrl ?? self::LIVE_WHATSAPP_BASE_URL;
    }

    /**
     * Returns the effective Netgsm legacy REST/XML API base URL (Voice Message, Fax, Landline).
     */
    public function getEffectiveLegacyBaseUrl(): string
    {
        return $this->legacyBaseUrl ?? self::LIVE_LEGACY_BASE_URL;
    }

    /**
     * Returns the effective API key for a given OAuth scope (`iys` falls back to primary `apiKey`).
     */
    public function getEffectiveApiKey(?string $scope = null): ?string
    {
        $effectiveScope = self::nullableString($scope) ?? $this->scope;

        if ($effectiveScope === $this->iysScope && $this->iysApiKey !== null) {
            return $this->iysApiKey;
        }

        return $this->apiKey;
    }

    /**
     * Indicates whether API key (refresh_token grant) authentication is configured.
     */
    public function hasApiKey(?string $scope = null): bool
    {
        return $this->getEffectiveApiKey($scope) !== null;
    }

    /**
     * Indicates whether username/password credentials (used by Sandbox, WhatsApp, Voice, Fax, and Landline) are configured.
     */
    public function hasCredentials(): bool
    {
        return $this->username !== null && $this->password !== null;
    }

    /**
     * Indicates whether a static pre-issued Bearer access token is configured.
     */
    public function hasStaticAccessToken(): bool
    {
        return $this->accessToken !== null;
    }

    /**
     * Indicates whether any valid authentication mechanism is configured.
     */
    public function hasAnyAuthentication(): bool
    {
        return $this->hasApiKey() || $this->iysApiKey !== null || $this->hasCredentials() || $this->hasStaticAccessToken();
    }

    /**
     * Computes a non-sensitive deterministic fingerprint used to isolate cache entries
     * when credentials, OAuth grant scope, or environment settings change.
     *
     * Because `POST /auth/v3/token/refresh` takes no `scope` parameter and Netgsm invalidates
     * the previous access token on each refresh, API-key (`refresh_token`) auth normalizes
     * the grant marker to `'refresh_token'` so SMS v3 and IYS v1 sharing a single `api_key`
     * share one cached token and distributed lock instead of invalidating each other.
     * Separate `api_key` vs `iys_api_key` values remain isolated via `$effectiveApiKey`.
     */
    public function getCacheFingerprint(?string $scopeOverride = null): string
    {
        $effectiveScope = self::nullableString($scopeOverride) ?? $this->scope;
        $effectiveApiKey = $this->getEffectiveApiKey($effectiveScope);
        $usesRefreshTokenGrant = $effectiveApiKey !== null && !($this->sandbox && $this->hasCredentials());

        $material = json_encode([
            $this->name,
            $this->sandbox ? 'sandbox' : 'live',
            $this->getEffectiveAuthBaseUrl(),
            $usesRefreshTokenGrant ? 'refresh_token' : $effectiveScope,
            $effectiveApiKey ?? '',
            $this->username ?? '',
            $this->password ?? '',
            $this->accessToken ?? '',
        ], JSON_THROW_ON_ERROR);

        return substr(hash('sha256', $material), 0, 32);
    }

    private static function nullableString(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function nullablePassword(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return $value;
    }

    private static function parseTimeout(mixed $value, string $accountName): float
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return 15.0;
        }

        if (is_int($value)) {
            return (float) $value;
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new ConfigurationException(sprintf('Invalid timeout for Netgsm account "%s": must be a finite number.', $accountName));
            }

            return $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if (preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)\z/', $trimmed) === 1) {
                $parsed = (float) $trimmed;
                if (is_finite($parsed)) {
                    return $parsed;
                }
            }
        }

        throw new ConfigurationException(sprintf('Invalid timeout for Netgsm account "%s": expected a finite numeric value.', $accountName));
    }

    private static function nullableUrl(mixed $value, string $field): ?string
    {
        $normalized = self::nullableString($value);
        if ($normalized === null) {
            return null;
        }

        if (preg_match('/[\s\x00-\x1F\x7F]/', $normalized) === 1) {
            throw new ConfigurationException(sprintf('Netgsm account "%s" must not contain whitespace or control characters.', $field));
        }

        $parts = parse_url($normalized);
        $scheme = is_array($parts) && isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        $host = is_array($parts) && isset($parts['host']) ? $parts['host'] : '';

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new ConfigurationException(sprintf('Netgsm account "%s" must be a valid http(s) base URL with a host.', $field));
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ConfigurationException(sprintf('Netgsm account "%s" must not embed credentials in the URL.', $field));
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new ConfigurationException(sprintf('Netgsm account "%s" must not contain query parameters or fragments.', $field));
        }

        return rtrim($normalized, '/');
    }
}
