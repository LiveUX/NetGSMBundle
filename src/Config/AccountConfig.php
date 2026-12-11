<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Config;

use LiveUX\NetgsmBundle\Auth\Token;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\UrlValidator;
use LiveUX\NetgsmBundle\Util\VarDumperRedactor;
use SensitiveParameter;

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
    public const int MAX_IYS_BRAND_CODE = 2_147_483_647;
    public const int MAX_APP_NAME_LENGTH = 50;
    public const int MAX_PARTNER_CODE_LENGTH = 32;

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

    /**
     * Non-sensitive SHA-256 fingerprint over all configuration fields used for O(1) client pool lookup.
     */
    public string $configHash;

    private string $defaultCacheFingerprint;

    private string $iysCacheFingerprint;

    public function __construct(
        string $name,
        public bool $sandbox = false,
        #[SensitiveParameter]
        ?string $apiKey = null,
        ?string $username = null,
        #[SensitiveParameter]
        ?string $password = null,
        #[SensitiveParameter]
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
        #[SensitiveParameter]
        ?string $iysApiKey = null,
        string $iysScope = 'iys',
    ) {
        VarDumperRedactor::register();

        if (!is_finite($timeout)) {
            throw new ConfigurationException('Netgsm account timeout must be a finite number.');
        }

        $normalizedAccessToken = PayloadCaster::toTrimmedStringOrNull($accessToken);
        if ($normalizedAccessToken !== null && preg_match(Token::BEARER_TOKEN_PATTERN, $normalizedAccessToken) !== 1) {
            throw new ConfigurationException('Netgsm account access_token must contain only printable non-whitespace ASCII characters (max 8192 bytes).');
        }

        $normalizedAppName = PayloadCaster::toTrimmedStringOrNull($appName);
        if ($normalizedAppName !== null && mb_strlen($normalizedAppName, 'UTF-8') > self::MAX_APP_NAME_LENGTH) {
            throw new ConfigurationException(sprintf('Netgsm account app_name cannot exceed %d characters.', self::MAX_APP_NAME_LENGTH));
        }

        $normalizedPartnerCode = PayloadCaster::toTrimmedStringOrNull($partnerCode);
        if ($normalizedPartnerCode !== null && mb_strlen($normalizedPartnerCode, 'UTF-8') > self::MAX_PARTNER_CODE_LENGTH) {
            throw new ConfigurationException(sprintf('Netgsm account partner_code cannot exceed %d characters.', self::MAX_PARTNER_CODE_LENGTH));
        }

        if ($iysBrandCode !== null && ($iysBrandCode < 1 || $iysBrandCode > self::MAX_IYS_BRAND_CODE)) {
            throw new ConfigurationException(sprintf('Netgsm account iys_brand_code must be between 1 and %d.', self::MAX_IYS_BRAND_CODE));
        }

        $this->name = PayloadCaster::toTrimmedStringOrNull($name) ?? 'default';
        $this->apiKey = PayloadCaster::toTrimmedStringOrNull($apiKey);
        $this->iysApiKey = PayloadCaster::toTrimmedStringOrNull($iysApiKey);
        $this->username = PayloadCaster::toTrimmedStringOrNull($username);
        $this->password = self::nullablePassword($password);
        $this->accessToken = $normalizedAccessToken;
        $this->scope = PayloadCaster::toTrimmedStringOrNull($scope) ?? 'sms';
        $this->iysScope = PayloadCaster::toTrimmedStringOrNull($iysScope) ?? 'iys';
        $this->defaultSender = PayloadCaster::toTrimmedStringOrNull($defaultSender);
        $this->appName = $normalizedAppName;
        $this->partnerCode = $normalizedPartnerCode;
        $this->authBaseUrl = UrlValidator::assertBaseUrl($authBaseUrl, 'auth_base_url');
        $this->smsBaseUrl = UrlValidator::assertBaseUrl($smsBaseUrl, 'sms_base_url');
        $this->timeout = max(1.0, $timeout);
        $this->tokenLeeway = max(0, $tokenLeeway);
        $this->iysBaseUrl = UrlValidator::assertBaseUrl($iysBaseUrl, 'iys_base_url');
        $this->iysBrandCode = $iysBrandCode;
        $this->whatsappBaseUrl = UrlValidator::assertBaseUrl($whatsappBaseUrl, 'whatsapp_base_url');
        $this->whatsappFrom = PayloadCaster::toTrimmedStringOrNull($whatsappFrom);
        $this->legacyBaseUrl = UrlValidator::assertBaseUrl($legacyBaseUrl, 'legacy_base_url');

        $this->defaultCacheFingerprint = $this->computeCacheFingerprint($this->scope, false);
        $sharesRefreshGrant = $this->iysApiKey === null && $this->apiKey !== null && !($this->sandbox && $this->hasCredentials());
        $this->iysCacheFingerprint = ($this->iysScope === $this->scope && $this->iysApiKey === null) || $sharesRefreshGrant
            ? $this->defaultCacheFingerprint
            : $this->computeCacheFingerprint($this->iysScope, true);
        $this->configHash = $this->computeConfigHash();
    }

    /**
     * Hydrates an AccountConfig instance from normalized Symfony bundle configuration.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(string $name, #[SensitiveParameter] array $data): self
    {
        $defaultEncoding = self::parseEncoding($data['default_encoding'] ?? SmsEncoding::DEFAULT->value, $name);
        $defaultIysFilter = self::parseIysFilter($data['default_iys_filter'] ?? IysFilter::NONE->value, $name);

        return new self(
            name: $name,
            sandbox: PayloadCaster::toBool($data['sandbox'] ?? null, false),
            apiKey: PayloadCaster::toTrimmedStringOrNull($data['api_key'] ?? null, allowInt: true),
            username: PayloadCaster::toTrimmedStringOrNull($data['username'] ?? null, allowInt: true),
            password: self::nullablePassword($data['password'] ?? null),
            accessToken: PayloadCaster::toTrimmedStringOrNull($data['access_token'] ?? null, allowInt: true),
            scope: PayloadCaster::toTrimmedStringOrNull($data['scope'] ?? null, allowInt: true) ?? 'sms',
            defaultSender: PayloadCaster::toTrimmedStringOrNull($data['default_sender'] ?? null, allowInt: true),
            defaultEncoding: $defaultEncoding,
            defaultIysFilter: $defaultIysFilter,
            appName: PayloadCaster::toTrimmedStringOrNull($data['app_name'] ?? null, allowInt: true),
            partnerCode: PayloadCaster::toTrimmedStringOrNull($data['partner_code'] ?? null, allowInt: true),
            enterpriseOtp: PayloadCaster::toBool($data['enterprise_otp'] ?? null, false),
            authBaseUrl: self::rawOptionalUrl($data['auth_base_url'] ?? null, 'auth_base_url'),
            smsBaseUrl: self::rawOptionalUrl($data['sms_base_url'] ?? null, 'sms_base_url'),
            timeout: self::parseTimeout($data['timeout'] ?? null, $name),
            tokenLeeway: PayloadCaster::toInt($data['token_leeway'] ?? null, 300),
            iysBaseUrl: self::rawOptionalUrl($data['iys_base_url'] ?? null, 'iys_base_url'),
            iysBrandCode: self::parseBrandCode($data['iys_brand_code'] ?? null, $name),
            whatsappBaseUrl: self::rawOptionalUrl($data['whatsapp_base_url'] ?? null, 'whatsapp_base_url'),
            whatsappFrom: PayloadCaster::toTrimmedStringOrNull($data['whatsapp_from'] ?? null, allowInt: true),
            legacyBaseUrl: self::rawOptionalUrl($data['legacy_base_url'] ?? null, 'legacy_base_url'),
            iysApiKey: PayloadCaster::toTrimmedStringOrNull($data['iys_api_key'] ?? null, allowInt: true),
            iysScope: PayloadCaster::toTrimmedStringOrNull($data['iys_scope'] ?? null, allowInt: true) ?? 'iys',
        );
    }

    /**
     * Masks sensitive credentials in `var_dump()`, `print_r()`, and Symfony `VarDumper` dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $vars = get_object_vars($this);
        foreach (['apiKey', 'iysApiKey', 'password', 'accessToken'] as $secretKey) {
            if ($vars[$secretKey] !== null) {
                $vars[$secretKey] = '[REDACTED]';
            }
        }
        unset($vars['defaultCacheFingerprint'], $vars['iysCacheFingerprint']);

        return $vars;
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
     * Returns the effective API key for a given OAuth scope (`iys` falls back to primary `apiKey`, while
     * default SMS calls with `$scope === null` never hijack `iysApiKey` even if `iysScope === scope`).
     */
    public function getEffectiveApiKey(?string $scope = null): ?string
    {
        $explicitScope = PayloadCaster::toTrimmedStringOrNull($scope);
        if ($explicitScope === null) {
            return $this->apiKey;
        }

        if ($explicitScope === $this->iysScope && $this->iysApiKey !== null && ($explicitScope !== $this->scope || $this->apiKey === null)) {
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
        return $this->apiKey !== null || $this->iysApiKey !== null || $this->hasCredentials() || $this->hasStaticAccessToken();
    }

    /**
     * Returns the precomputed (or scope-specific) non-sensitive deterministic cache fingerprint.
     */
    public function getCacheFingerprint(?string $scopeOverride = null): string
    {
        if ($scopeOverride === null) {
            return $this->defaultCacheFingerprint;
        }

        $effectiveScope = PayloadCaster::toTrimmedStringOrNull($scopeOverride) ?? $this->scope;
        if ($effectiveScope === $this->scope) {
            return $this->defaultCacheFingerprint;
        }
        if ($effectiveScope === $this->iysScope) {
            return $this->iysCacheFingerprint;
        }

        return $this->computeCacheFingerprint($effectiveScope, false);
    }

    private function computeCacheFingerprint(string $effectiveScope, bool $preferIysKey): string
    {
        $effectiveApiKey = $preferIysKey && $this->iysApiKey !== null
            ? $this->iysApiKey
            : $this->getEffectiveApiKey($effectiveScope);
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

    private function computeConfigHash(): string
    {
        return hash('sha256', json_encode([
            $this->defaultCacheFingerprint,
            $this->iysCacheFingerprint,
            $this->scope,
            $this->iysScope,
            $this->defaultSender ?? '',
            $this->defaultEncoding->value,
            $this->defaultIysFilter->value,
            $this->appName ?? '',
            $this->partnerCode ?? '',
            $this->enterpriseOtp,
            $this->timeout,
            $this->tokenLeeway,
            $this->authBaseUrl,
            $this->smsBaseUrl,
            $this->iysBaseUrl,
            $this->whatsappBaseUrl,
            $this->legacyBaseUrl,
            $this->getEffectiveSmsBaseUrl(),
            $this->getEffectiveIysBaseUrl(),
            $this->iysBrandCode ?? 0,
            $this->getEffectiveWhatsAppBaseUrl(),
            $this->whatsappFrom ?? '',
            $this->getEffectiveLegacyBaseUrl(),
        ], JSON_THROW_ON_ERROR));
    }

    private static function parseEncoding(mixed $rawValue, string $name): SmsEncoding
    {
        if (!is_string($rawValue)) {
            throw new ConfigurationException(sprintf('Invalid default_encoding for Netgsm account "%s": expected string.', $name));
        }
        $rawEncoding = strtoupper(trim($rawValue));
        $encoding = SmsEncoding::tryFrom($rawEncoding);
        if ($encoding === null) {
            throw new ConfigurationException(sprintf('Invalid default_encoding "%s" for Netgsm account "%s". Allowed: DEFAULT, TURKISH, UNICODE.', $rawEncoding, $name));
        }

        return $encoding;
    }

    private static function parseIysFilter(mixed $rawValue, string $name): IysFilter
    {
        if (!is_string($rawValue)) {
            throw new ConfigurationException(sprintf('Invalid default_iys_filter for Netgsm account "%s": expected string.', $name));
        }
        $rawIysFilter = strtoupper(trim($rawValue));
        $filter = IysFilter::tryFrom($rawIysFilter);
        if ($filter === null) {
            throw new ConfigurationException(sprintf('Invalid default_iys_filter "%s" for Netgsm account "%s". Allowed: NONE, BRAND, RETAILER, BRAND_AND_RETAILER.', $rawIysFilter, $name));
        }

        return $filter;
    }

    private static function parseBrandCode(mixed $value, string $accountName): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        $parsed = PayloadCaster::toNullableInt($value);
        if ($parsed === null) {
            throw new ConfigurationException(sprintf('Invalid iys_brand_code for Netgsm account "%s": expected integer between 1 and %d.', $accountName, self::MAX_IYS_BRAND_CODE));
        }

        return $parsed;
    }

    private static function rawOptionalUrl(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value)) {
            throw new ConfigurationException(sprintf('Netgsm account "%s" must be a valid http(s) base URL string.', $field));
        }

        return (string) $value;
    }

    private static function nullablePassword(#[SensitiveParameter] mixed $value): ?string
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
}
