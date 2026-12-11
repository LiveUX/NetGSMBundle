# Security Policy

## Supported Versions

| Version | Supported |
| :--- | :---: |
| `0.1.x` / `1.x` | Yes |

## Security Practices Built Into This Bundle

- **Zero secrets in container parameters, stack traces, `var_dump()`, Symfony `VarDumper`, logs, or Web Profiler:**
  - Account credentials are bound privately to `NetgsmConfig` (never published in global Symfony container parameters such as `debug:container --parameters`).
  - All secret-bearing parameters carry PHP 8.2+ `#[SensitiveParameter]`, sensitive value objects (`AccountConfig`, `NetgsmConfig`, `Token`, `SendOtpRequest`, `BeforeSmsSendEvent`, `WebhookRegistrationRequest`, `WebhookResponse`, `SaveIysWebhookRequest`, `SendWhatsAppTemplateRequest`, `StartVoiceMessageRequest`, `StartDynamicVoiceMessageRequest`) implement redacting `__debugInfo()` handlers, and `VarDumperRedactor` registers Symfony `VarDumper` object casters so `dump()`, Event Profiler panels, and debug exception pages never leak raw properties.
  - `SecretRedactor` scrubs `Authorization`, `Proxy-Authorization`, `X-Api-Key`, `access_token`, `refresh_token`, standalone Bearer JWTs, `api_key`, `iys_api_key`, `password`, `pin`, webhook secret headers, URL query tokens (including `<url>` XML tags and presigned URLs), SMS OTP message bodies (`POST /send/otp`), and WhatsApp authentication template parameters, while neutralizing log-injection control characters (`CR`/`LF`/`NUL`/ANSI CSI) with fail-closed PCRE fallback.
- **Outbound HTTP redirect, duration & bounded-response defenses:** All 5 HTTP transports enforce `'max_redirects' => 0` (preventing 302-redirect credential leakage or SSRF), hard `'max_duration'` wall-clock caps, and chunk-bounded response streaming (`1 MB` on Auth v3, `16 MB` on REST/XML APIs) that cancels oversized or gzip-bomb responses before buffering into RAM.
- **SSRF & TLS enforcement (`UrlValidator`):** Custom API base URLs forbid cleartext `http://` on non-loopback hosts, URL credentials, dot-segment path traversal, query/fragment components, and cloud metadata IMDS endpoints (`169.254.169.254`, `100.100.100.200`, `fd00:ec2::254`, `metadata.google.internal`, `instance-data`). Outbound webhook/media URLs reject localhost, trailing-dot FQDNs (`localhost.`), RFC 1918 private networks, CGNAT, link-local, RFC 6890 non-global CIDRs, WHATWG decimal/octal/hex/shorthand IPv4 literals, and embedded-IPv4 IPv6 transition prefixes (`::ffff:0:0/96`, `::/96`, `64:ff9b::/96` NAT64, `2002::/16` 6to4).
- **Stream-wrapper, UNC/ADS & TOCTOU-hardened file uploads (`UploadFileValidator` & `MultipartBodyBuilder`):** Blocks PHP stream wrappers (`php://`, `phar://`, `ftp://`, `zlib://`, `data://`, `zip://`), Windows UNC/SMB shares (including mixed-slash `\/server\share`), NTFS Alternate Data Streams (`file.wav:stream`), drive-relative paths (`C:file`), non-regular device/FIFO descriptors (`S_IFREG`), sensitive server extensions (`.env`, `.php`, `.phar`, `.pem`, `.key`, `.sqlite`, etc.), and TOCTOU file-swap races via single-fd reading (`<= 1 MB`) and `(dev, ino)` descriptor verification on `64 KB` chunked streams (`> 1 MB`).
- **Hardened, fail-closed webhook endpoints (`WebhookController`, `WebhookHeaderVerifier` & `WebhookPayloadParser`):**
  - Enforces `POST` (`405`), rejects duplicate `Content-Type`/`Content-Length` headers and browser form-POST CSRF media types (`text/plain`, `multipart/form-data` -> `415`), supports optional IP/CIDR allowlisting (`webhooks.trusted_ips` -> `403`), caps request body size on both seekable and non-seekable streams (`webhooks.max_payload_bytes`, default `1 MB` -> `413`), rejects `\u0000` NUL bytes across all channels, emits `Cache-Control: no-store` + `X-Content-Type-Options: nosniff`, denylists ambient HTTP headers (`Host`, `Content-Type`, `User-Agent`, `X-Forwarded-*`), and verifies secrets with constant-length HMAC (`hash_hmac` + `hash_equals`).
- **XXE / UTF-7 & Multi-byte XML Entity Bomb Defense (`LandlineClient`):** Enforces a 5 MB XML cap, validates UTF-8, rejects NUL bytes, UTF-16/UTF-32 BOMs, and any non-UTF-8 `<?xml ... encoding="..."?>` declaration (blocking UTF-7 entity bombs) prior to `DOCTYPE`/`ENTITY` inspection, parses with `LIBXML_NONET | LIBXML_NOCDATA`, and verifies empty DOM `doctype`.
- **CLI Terminal Escape Sanitization (`CliOptionParser`):** Strips ANSI CSI/OSC escape sequences (including OSC-52 clipboard writes), C0/C1 control bytes, and BiDi overrides, and escapes Symfony Console formatter tags on untrusted remote strings before rendering tables.
- **Sandbox isolation & high-concurrency lock-safe token rotation:** Setting `sandbox: true` blocks accidental live calls to non-sandbox APIs, and `TokenManager` coordinates cluster-wide JWT rotation via PSR-6 cache + `symfony/lock` with non-blocking soft-leeway refresh and transient outage fallback.
- **Encrypted Admin Panel storage guidance:** See [Guide 12: Admin Panel & Dynamic Configuration](docs/en/12-admin-panel-and-dynamic-configuration.md) for encrypting API keys and passwords at rest using `sodium_crypto_secretbox`.

## Reporting a Vulnerability

Please **do not** open a public GitHub issue for security vulnerabilities.
Instead, report vulnerabilities privately through GitHub Security Advisories at:
https://github.com/LiveUX/NetGSMBundle/security/advisories/new
