<p align="center">
  <a href="https://github.com/LiveUX/NetGSMBundle/actions/workflows/ci.yml"><img src="https://github.com/LiveUX/NetGSMBundle/actions/workflows/ci.yml/badge.svg" alt="CI Status"></a>
  <a href="https://liveux.github.io/NetGSMBundle/"><img src="https://img.shields.io/badge/Docs-GitHub%20Pages%20(EN%20%7C%20TR)-0EA5E9?style=flat-square&logo=vitepress&logoColor=white" alt="Documentation"></a>
  <a href="https://packagist.org/packages/liveux/netgsm-bundle"><img src="https://img.shields.io/packagist/v/liveux/netgsm-bundle?style=flat-square&color=0EA5E9" alt="Latest Version"></a>
  <a href="https://symfony.com"><img src="https://img.shields.io/badge/Symfony-6.4%20LTS%20%7C%207.2%2B%20%7C%208.x-000000?style=flat-square&logo=symfony" alt="Symfony 6.4 LTS | 7.2+ | 8.x"></a>
  <a href="https://www.php.net"><img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square&logo=php&logoColor=white" alt="PHP 8.3+"></a>
  <a href="https://github.com/LiveUX/NetGSMBundle/blob/main/LICENSE"><img src="https://img.shields.io/badge/License-MIT-10B981?style=flat-square" alt="MIT License"></a>
</p>

# LiveUX NetgsmBundle

Complete, production-grade **Symfony Bundle for ALL Netgsm APIs** (`Authorization API v3`, `SMS API v3 + Sandbox v3`, `IYS API v1`, `WhatsApp Business API v1`, `Voice Message API`, `Fax API`, and `Landline API`) supporting **Symfony 6.4 LTS, 7.2+ and 8.x** (PHP 8.3+).

Engineered with **55 typed API endpoints**, **cluster-safe Bearer token caching & `symfony/lock` coordination**, **multi-account profiles**, **5 Webhook receivers**, **Symfony Notifier**, **Symfony Messenger**, **Web Profiler DataCollector**, **9 CLI commands**, and a ready-to-deploy **VitePress EN/TR docs site**.

**Documentation:** [Interactive Docs (GitHub Pages)](https://liveux.github.io/NetGSMBundle/) · [English (`docs/en`)](docs/en/README.md) · [Türkçe (`docs/tr`)](docs/tr/README.md) · [Changelog](CHANGELOG.md)

---

## Complete Netgsm API Coverage (7 Services · 55 Endpoints)

| Netgsm Service | Manager Method / Interface | Capabilities |
| :--- | :--- | :--- |
| **Authorization API v3** | Automatic via `TokenManager` | Portal API Key (`POST /token/refresh`), Sandbox/Credential grant (`POST /token`), PSR-6 cache, `symfony/lock` double-checked locking, rotated `refresh_token`, single `401` retry, RFC 9457 Problem errors |
| **SMS API v3 + Sandbox** | `$netgsm->sms()` / `SmsClientInterface` | All **21 endpoints**: `send`, `send/otp` (`x-client: enterprise`), `send/template`, `directory/send`, `length`, `cancel`, `report`, `stats`, `inbox`, `senders`, `senders/default`, `templates`, `blacklist`, `webhooks/report`, `webhooks/inbox`, `balance` (`stip=1\|2\|3` + 12 service groups) |
| **IYS API v1** | `$netgsm->iys()` / `IysClientInterface` | All **3 endpoints**: single & bulk `GET /consents` (up to 1,000 items), `POST /consents` (up to 500 permissions + partial `erroritem`), `POST /webhooks` + `/webhooks/netgsm/iys` receiver & `liveux:netgsm:iys-search` CLI |
| **WhatsApp API v1** | `$netgsm->whatsapp()` / `WhatsAppClientInterface` | All **18 endpoints**: text, template, OTP (`netgsm_verify_code`), image/video/document/audio (multipart file or URL), location, emoji reaction, markAsRead, 2FA PIN, message history, template CRUD, business profile & avatar + webhook receiver |
| **Voice Message API** | `$netgsm->voiceMessage()` / `VoiceMessageClientInterface` | All **5 endpoints**: simple & dynamic multi-step TTS/audio scenarios, DTMF keypress actions, `.wav` upload & list, scheduled cancel, reports + webhook receiver |
| **Fax API** | `$netgsm->fax()` / `FaxClientInterface` | All **4 endpoints**: multipart upload, multi-recipient send, 1-step `uploadAndSend()`, incoming faxes, transmission reports |
| **Landline API** | `$netgsm->landline()` / `LandlineClientInterface` | All **2 endpoints**: Call Detail Records (`INCOMING`, `OUTGOING`, `MISSED`, `ALL`) and voicemail recordings (JSON & XML parsing) |
| **Symfony Ecosystem** | Optional Zero-Lock-In Bridges | **Notifier** (`netgsm://` DSN + `NetgsmOptions`), **Messenger** async handlers, **5 Webhook routes** (`report`, `inbox`, `whatsapp`, `voice`, `iys`), **Web Profiler DataCollector** (secret-redacted), **9 CLI Commands** |

---

## Quick Start

### 1. Install via Composer

```bash
composer require liveux/netgsm-bundle
```

Optional Symfony integrations (auto-detected when installed):

```bash
composer require symfony/lock symfony/notifier symfony/messenger symfony/console
```

### 2. Configure Accounts (`config/packages/liveux_netgsm.yaml`)

```yaml
liveux_netgsm:
    default_account: default
    cache_pool: cache.app
    lock_factory: lock.default.factory
    webhooks:
        enabled: true
        allow_unauthenticated: false                     # Fail-closed: rejects webhooks until a matching *_header is set
        report_header: '%env(default::NETGSM_WEBHOOK_REPORT_HEADER)%'
        inbox_header: '%env(default::NETGSM_WEBHOOK_INBOX_HEADER)%'
        whatsapp_header: '%env(default::NETGSM_WEBHOOK_WHATSAPP_HEADER)%'
        voice_header: '%env(default::NETGSM_WEBHOOK_VOICE_HEADER)%'
        iys_header: '%env(default::NETGSM_WEBHOOK_IYS_HEADER)%'
    accounts:
        default:
            sandbox: false
            api_key: '%env(NETGSM_API_KEY)%'             # SMS v3 & IYS v1 Bearer auth
            username: '%env(default::NETGSM_USERNAME)%'  # WhatsApp, Voice, Fax, Landline
            password: '%env(default::NETGSM_PASSWORD)%'
            default_sender: '%env(NETGSM_SENDER)%'
            default_encoding: TURKISH
            default_iys_filter: NONE
            iys_brand_code: 123456
            whatsapp_from: '90850XXXXXXX'

        sandbox:
            sandbox: true
            username: '8500000000'
            password: 'password001'
            default_sender: 'TESTHEADER'
            default_encoding: TURKISH
```

### 3. Use Any Netgsm Service via Dependency Injection

```php
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartVoiceMessageRequest;

final readonly class CommunicationService
{
    public function __construct(
        private NetgsmManagerInterface $netgsm,
    ) {
    }

    public function notifyAllChannels(string $phone): void
    {
        // 1. SMS API v3
        $this->netgsm->sms()->sendText($phone, 'Siparişiniz kargoya verildi.');

        // 2. OTP SMS v3
        $this->netgsm->sms()->sendOtpText($phone, 'Dogrulama kodunuz: 482910');

        // 3. IYS API v1
        $this->netgsm->iys()->searchConsent('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ);

        // 4. WhatsApp Business API v1
        $this->netgsm->whatsapp()->sendOtp('905321234567', '482910');

        // 5. Voice Message API
        $this->netgsm->voiceMessage()->startSimple(new StartVoiceMessageRequest(['5321234567'], text: 'Siparişiniz yola çıktı.'));

        // 6. Fax API & 7. Landline API
        // $this->netgsm->fax()->uploadAndSend('/path/to/invoice.pdf', ['3121112233']);
        // $this->netgsm->landline()->getCallDetails();
    }
}
```

---

## Documentation Index

| Topic | English | Türkçe |
| :--- | :--- | :--- |
| Overview | [docs/en/README.md](docs/en/README.md) | [docs/tr/README.md](docs/tr/README.md) |
| 1. Installation & Multi-Account Configuration | [01-installation-and-configuration.md](docs/en/01-installation-and-configuration.md) | [01-kurulum-ve-yapilandirma.md](docs/tr/01-kurulum-ve-yapilandirma.md) |
| 2. Sending SMS, OTP, Templates & Directory | [02-sending-sms-otp-templates-and-directory.md](docs/en/02-sending-sms-otp-templates-and-directory.md) | [02-sms-otp-sablon-ve-rehber-gonderimi.md](docs/tr/02-sms-otp-sablon-ve-rehber-gonderimi.md) |
| 3. Reports, Stats, Inbox, Senders, Blacklist & Balance | [03-reports-stats-inbox-senders-blacklist-and-balance.md](docs/en/03-reports-stats-inbox-senders-blacklist-and-balance.md) | [03-raporlar-istatistik-gelen-kutusu-basliklar-kara-liste-ve-bakiye.md](docs/tr/03-raporlar-istatistik-gelen-kutusu-basliklar-kara-liste-ve-bakiye.md) |
| 4. Auth v3, Token Caching & Multi-Worker Locking | [04-authentication-caching-and-concurrency.md](docs/en/04-authentication-caching-and-concurrency.md) | [04-kimlik-dogrulama-onbellek-ve-eszamanlilik.md](docs/tr/04-kimlik-dogrulama-onbellek-ve-eszamanlilik.md) |
| 5. Webhooks & Symfony Events | [05-webhooks-and-events.md](docs/en/05-webhooks-and-events.md) | [05-webhooklar-ve-olaylar.md](docs/tr/05-webhooklar-ve-olaylar.md) |
| 6. Notifier, Messenger, Web Profiler & CLI | [06-notifier-messenger-profiler-and-cli.md](docs/en/06-notifier-messenger-profiler-and-cli.md) | [06-notifier-messenger-profiler-ve-cli.md](docs/tr/06-notifier-messenger-profiler-ve-cli.md) |
| 7. Sandbox Testing & Error Handling | [07-sandbox-testing-and-error-handling.md](docs/en/07-sandbox-testing-and-error-handling.md) | [07-sandbox-testi-ve-hata-yonetimi.md](docs/tr/07-sandbox-testi-ve-hata-yonetimi.md) |
| 8. IYS Consent Management (IYS API v1) | [08-iys-consent-management.md](docs/en/08-iys-consent-management.md) | [08-iys-izin-yonetimi.md](docs/tr/08-iys-izin-yonetimi.md) |
| 9. WhatsApp Business API v1 | [09-whatsapp-business-api.md](docs/en/09-whatsapp-business-api.md) | [09-whatsapp-business-api.md](docs/tr/09-whatsapp-business-api.md) |
| 10. Voice Message, Fax & Landline APIs | [10-voice-message-fax-and-landline.md](docs/en/10-voice-message-fax-and-landline.md) | [10-sesli-mesaj-faks-ve-sabit-telefon.md](docs/tr/10-sesli-mesaj-faks-ve-sabit-telefon.md) |
| 11. Free Docs Hosting (GitHub Pages / VitePress) | [11-free-docs-hosting-and-deployment.md](docs/en/11-free-docs-hosting-and-deployment.md) | [11-ucretsiz-dokuman-yayinlama-rehberi.md](docs/tr/11-ucretsiz-dokuman-yayinlama-rehberi.md) |
| 12. Admin Panel & Dynamic DB Configuration | [12-admin-panel-and-dynamic-configuration.md](docs/en/12-admin-panel-and-dynamic-configuration.md) | [12-admin-paneli-ve-dinamik-yapilandirma.md](docs/tr/12-admin-paneli-ve-dinamik-yapilandirma.md) |

---

## Quality Assurance

```bash
composer qa            # composer validate --strict + PHP-CS-Fixer + PHPStan Level 8 + PHPUnit
composer test:sandbox  # Live end-to-end integration tests against Netgsm Sandbox v3
npm --prefix docs run build  # Build bilingual VitePress documentation site
```

## License

Released under the [MIT License](LICENSE).
