# Security Policy

## Supported Versions

| Version | Supported |
| :--- | :---: |
| `1.x` | Yes |

## Security Practices Built Into This Bundle

- **No secrets or OTP codes in logs or Web Profiler:** `AuthClient`, `NetgsmHttpClient`, `IysHttpClient`, `WhatsAppHttpClient`, `LegacyHttpClient`, and `NetgsmDataCollector` redact `Authorization`, `access_token`, `refresh_token`, `api_key`, `password`, webhook authentication headers, and OTP message bodies (`POST /send/otp`) before storing telemetry or constructing transport exception messages.
- **Fail-closed, constant-time webhook verification:** `WebhookHeaderVerifier` rejects incoming webhooks unless a matching secret header is configured (unless `allow_unauthenticated: true` is explicitly opted into) and validates headers using PHP's constant-time `hash_equals()`.
- **HTTPS-only official defaults:** All 4 official Netgsm domains (`ext-api.netgsm.com.tr`, `ext-sandbox.netgsm.com.tr`, `whatsappapi.netgsm.com.tr`, and `api.netgsm.com.tr`) use HTTPS exclusively. Auth v3, SMS v3, and IYS v1 authenticate via JSON bodies + Bearer JWTs; WhatsApp Business v1 uses HTTPS Basic Auth; legacy Voice/Fax/Landline endpoints use HTTPS XML/multipart/POST queries with mandatory URL credential scrubbing on any transport error.
- **Sandbox isolation:** Setting `sandbox: true` blocks accidental live calls to Netgsm APIs that lack a sandbox environment (IYS, WhatsApp, Voice Message, Fax, Landline) unless custom base URLs are explicitly configured.
- **Distributed lock-safe token rotation:** `TokenManager` integrates with `symfony/lock` so multi-worker deployments coordinate token refresh safely without invalidating active tokens.
- **Encrypted Admin Panel storage guidance:** See [Guide 12: Admin Panel & Dynamic Configuration](docs/en/12-admin-panel-and-dynamic-configuration.md) for encrypting API keys and passwords at rest using `sodium_crypto_secretbox`.

## Reporting a Vulnerability

Please **do not** open a public GitHub issue for security vulnerabilities.
Instead, report vulnerabilities privately through GitHub Security Advisories at:
https://github.com/LiveUX/NetGSMBundle/security/advisories/new
