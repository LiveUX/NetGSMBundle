# 1. Installation & Multi-Account Configuration

## Requirements

- **PHP:** `8.3` or higher (`8.4` fully supported)
- **Symfony:** `6.4 LTS`, `7.2+`, or `8.x`
- **Netgsm Account:** An active Netgsm API sub-user API key (for live traffic) or Netgsm's official free Sandbox demo credentials (`8500000000` / `password001`).

## Step 1: Install the Bundle

```bash
composer require liveux/netgsm-bundle
```

Optional Symfony integrations are detected automatically without hard dependencies:

```bash
# Recommended for cluster-safe token rotation & CLI diagnostics
composer require symfony/lock symfony/console

# Optional ecosystem integrations
composer require symfony/notifier symfony/messenger
```

## Step 2: Register the Bundle

If Symfony Flex does not automatically add it, register `NetgsmBundle` in `config/bundles.php`:

```php
<?php

return [
    // ...
    LiveUX\NetgsmBundle\NetgsmBundle::class => ['all' => true],
];
```

## Step 3: Obtaining Your Netgsm v3 API Key (Live Environment)

Netgsm API v3 uses Bearer JWT authentication issued via **Authorization API v3** instead of legacy Basic Auth passwords:

1. Sign in to the Netgsm Web Portal as the **main account**.
2. Navigate to **Abonelik İşlemleri → Alt Kullanıcı Hesapları**.
3. Click the **API Anahtarı (`</>`)** button on your API sub-user row.
4. Confirm the SMS verification code sent to the main account phone and copy the UUID API key.
5. Store the key in `.env.local` or Symfony Secrets Vault (`php bin/console secrets:set NETGSM_API_KEY`). Never commit it to source control.

## Step 4: Full Configuration Reference (`config/packages/liveux_netgsm.yaml`)

```yaml
liveux_netgsm:
    # Default account profile name (defaults to the first configured account when omitted)
    default_account: default

    # Optional custom HttpClientInterface service ID (null uses FrameworkBundle's http_client)
    http_client: null

    # PSR-6 cache pool used to share Bearer tokens and rotated refresh tokens across requests
    # Set to null to disable persistent caching
    cache_pool: cache.app

    # Optional symfony/lock LockFactory service ID to coordinate token refresh across workers
    # Set to null to disable distributed locking
    lock_factory: lock.default.factory

    profiler:
        # null = auto-enabled only when WebProfilerBundle is registered in the kernel and kernel.debug is true (or set true/false explicitly)
        enabled: null

    webhooks:
        # Enables WebhookController for POST /report, /inbox, /whatsapp, /voice, and /iys
        enabled: false
        # Fail-closed by default: rejects requests without a configured secret header/query token unless set to true
        allow_unauthenticated: false
        # Optional list of allowed source IPv4/IPv6 addresses or CIDR ranges (empty = allow any IP with valid secret)
        trusted_ips: []
        # Maximum accepted webhook HTTP request body size in bytes (min 1024, default 1 MB -> 413 Payload Too Large)
        max_payload_bytes: 1048576
        # Constant-time authentication ("Header-Name: secret-value" or "query:param=secret-value") verified on incoming POSTs
        report_header: '%env(default::NETGSM_WEBHOOK_REPORT_HEADER)%'
        inbox_header: '%env(default::NETGSM_WEBHOOK_INBOX_HEADER)%'
        whatsapp_header: '%env(default::NETGSM_WEBHOOK_WHATSAPP_HEADER)%'
        voice_header: '%env(default::NETGSM_WEBHOOK_VOICE_HEADER)%'
        iys_header: '%env(default::NETGSM_WEBHOOK_IYS_HEADER)%'

    accounts:
        default:
            sandbox: false
            api_key: '%env(NETGSM_API_KEY)%'
            iys_api_key: null              # Optional separate API key UUID for IYS API v1
            username: '%env(default::NETGSM_USERNAME)%' # Required for WhatsApp, Voice, Fax, Landline
            password: '%env(default::NETGSM_PASSWORD)%'
            access_token: null             # Optional static Bearer JWT (bypasses Auth API v3)
            scope: 'sms'                   # OAuth scope for SMS password grant
            iys_scope: 'iys'               # OAuth scope for IYS API v1
            default_sender: '%env(NETGSM_SENDER)%'
            default_encoding: TURKISH      # DEFAULT (schema default) | TURKISH | UNICODE
            default_iys_filter: NONE       # NONE | BRAND | RETAILER | BRAND_AND_RETAILER
            app_name: 'MySymfonyApp'       # Max 50 chars
            partner_code: null             # Max 32 chars
            enterprise_otp: false          # True only if Netgsm Enterprise OTP is enabled
            iys_brand_code: null           # Default IYS brandCode integer
            whatsapp_from: null            # Default WhatsApp Business sender number (e.g. 90850XXXXXXX)
            auth_base_url: null            # Optional custom Auth v3 base URL override
            sms_base_url: null             # Optional custom SMS v3 base URL override
            iys_base_url: null             # Optional custom IYS v1 base URL override
            whatsapp_base_url: null        # Optional custom WhatsApp v1 base URL override
            legacy_base_url: null          # Optional custom Voice/Fax/Landline base URL override
            timeout: 15.0                  # HTTP timeout in seconds
            token_leeway: 300              # Refresh token 300s before JWT expiry

        marketing:
            sandbox: false
            api_key: '%env(NETGSM_MARKETING_API_KEY)%'
            default_sender: '%env(NETGSM_MARKETING_SENDER)%'
            default_encoding: TURKISH
            default_iys_filter: BRAND_AND_RETAILER

        sandbox:
            sandbox: true
            username: '8500000000'
            password: 'password001'
            default_sender: 'TESTHEADER'
            default_encoding: TURKISH
```

## Using Single vs. Multi-Account Injection

- **Single-account convenience (all 6 API domains):** Autowire any of the 6 default-account interfaces directly (`SmsClientInterface`, `IysClientInterface`, `WhatsAppClientInterface`, `VoiceMessageClientInterface`, `FaxClientInterface`, `LandlineClientInterface`). Each is backed by a dynamic proxy that always resolves the current `default_account` at call time — safe for Admin Panel DB updates and long-running workers.
- **Multi-account switching:** Type-hint `LiveUX\NetgsmBundle\NetgsmManagerInterface` and call `$netgsm->sms('marketing')`, `$netgsm->iys('default')`, `$netgsm->whatsapp('support')`, `$netgsm->voiceMessage()`, `$netgsm->fax()`, or `$netgsm->landline()`.

Each account maintains an isolated token cache key (`liveux_netgsm_token_<fingerprint>`) and independent default sender, encoding, IYS filter, and sandbox setting.

> **Managing Netgsm credentials from an Admin Panel / Database?**
> See [12. Admin Panel & Dynamic Database Configuration](12-admin-panel-and-dynamic-configuration.md) to load encrypted API keys dynamically via `AccountConfigProviderInterface` (and webhook secrets via `WebhookConfigProviderInterface`) and build a live **"Test Connection"** button.
