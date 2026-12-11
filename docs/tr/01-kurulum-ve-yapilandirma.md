# 1. Kurulum ve Çoklu Hesap Yapılandırması

## Gereksinimler

- **PHP:** `8.3` veya üzeri (`8.4` tam destekli)
- **Symfony:** `6.4 LTS`, `7.2+` veya `8.x`
- **Netgsm Hesabı:** Canlı ortam için Netgsm Portal API Anahtarı (UUID) veya ücretsiz resmi Sandbox demo hesabı (`8500000000` / `password001`).

## Adım 1: Paketi Kurun

```bash
composer require liveux/netgsm-bundle
```

Opsiyonel Symfony bileşenleri kuruluysa otomatik algılanır (zorunlu bağımlılık değildir):

```bash
# Çoklu sunucu/işçi güvenliği ve CLI araçları için önerilir
composer require symfony/lock symfony/console

# Opsiyonel ekosistem entegrasyonları
composer require symfony/notifier symfony/messenger
```

## Adım 2: Bundle'ı Kaydedin

Symfony Flex otomatik eklemezse `config/bundles.php` dosyasına ekleyin:

```php
<?php

return [
    // ...
    LiveUX\NetgsmBundle\NetgsmBundle::class => ['all' => true],
];
```

## Adım 3: Netgsm Portalından v3 API Anahtarı Alma (Canlı Ortam)

Netgsm API v3, eski Basic Auth yerine **Authorization API v3** üzerinden üretilen Bearer JWT token kullanır:

1. Netgsm Web Portalına **ana hesap** ile giriş yapın.
2. **Abonelik İşlemleri → Alt Kullanıcı Hesapları** ekranına gidin.
3. API alt kullanıcısının satırındaki **API Anahtarı (`</>`)** butonuna tıklayın.
4. Ana hesabın kayıtlı telefonuna gelen doğrulama kodunu girin ve UUID API anahtarını kopyalayın.
5. Anahtarı `.env.local` dosyasında veya Symfony Secrets Vault içinde (`php bin/console secrets:set NETGSM_API_KEY`) saklayın; kesinlikle kaynak koda yazmayın.

## Adım 4: Tam Yapılandırma Referansı (`config/packages/liveux_netgsm.yaml`)

```yaml
liveux_netgsm:
    # Varsayılan hesap adı (boş bırakılırsa ilk tanımlı hesap seçilir)
    default_account: default

    # Opsiyonel özel HttpClientInterface servis kimliği (null ise FrameworkBundle http_client kullanılır)
    http_client: null

    # Bearer token ve dönen refresh_token saklamak için PSR-6 cache havuzu (devre dışı bırakmak için null)
    cache_pool: cache.app

    # Çoklu worker/sunucu ortamlarında eşzamanlı token yenilemeyi kilitlemek için LockFactory (null: kapalı)
    lock_factory: lock.default.factory

    profiler:
        # null = yalnızca WebProfilerBundle kernel'da kayıtlı ve kernel.debug=true ise otomatik etkinleşir (veya açıkça true/false verin)
        enabled: null

    webhooks:
        # POST /report, /inbox, /whatsapp, /voice ve /iys webhook controller'ını etkinleştirir
        enabled: false
        # Varsayılan olarak fail-closed çalışır: gizli başlık veya sorgu parametresi tanımlı değilse istekleri reddeder
        allow_unauthenticated: false
        # Opsiyonel güvenilir kaynak IPv4/IPv6 veya CIDR listesi (boş bırakılırsa geçerli gizli anahtara sahip tüm IP'ler kabul edilir)
        trusted_ips: []
        # Kabul edilen azami webhook HTTP gövde boyutu (bayt, en az 1024, varsayılan 1 MB -> aşılırsa 413 döner)
        max_payload_bytes: 1048576
        # Gelen webhook isteklerinde sabit zamanlı doğrulama ("Header-Adi: gizliDeger" veya "query:param=gizliDeger")
        report_header: '%env(default::NETGSM_WEBHOOK_REPORT_HEADER)%'
        inbox_header: '%env(default::NETGSM_WEBHOOK_INBOX_HEADER)%'
        whatsapp_header: '%env(default::NETGSM_WEBHOOK_WHATSAPP_HEADER)%'
        voice_header: '%env(default::NETGSM_WEBHOOK_VOICE_HEADER)%'
        iys_header: '%env(default::NETGSM_WEBHOOK_IYS_HEADER)%'

    accounts:
        default:
            sandbox: false
            api_key: '%env(NETGSM_API_KEY)%'
            iys_api_key: null              # İYS API v1 için opsiyonel ayrı API anahtarı UUID'si
            username: '%env(default::NETGSM_USERNAME)%' # WhatsApp, Sesli Mesaj, Faks ve Sabit Hat için
            password: '%env(default::NETGSM_PASSWORD)%'
            access_token: null             # Opsiyonel statik Bearer JWT (Auth API v3'ü atlar)
            scope: 'sms'                   # SMS şifre akışı için OAuth scope
            iys_scope: 'iys'               # İYS API v1 için OAuth scope
            default_sender: '%env(NETGSM_SENDER)%'
            default_encoding: TURKISH      # DEFAULT (şema varsayılanı) | TURKISH | UNICODE
            default_iys_filter: NONE       # NONE | BRAND | RETAILER | BRAND_AND_RETAILER
            app_name: 'Uygulamam'          # En fazla 50 karakter
            partner_code: null             # En fazla 32 karakter
            enterprise_otp: false          # Sadece kurumsal OTP tanımlı hesaplarda true yapın
            iys_brand_code: null           # İYS için varsayılan marka kodu (tam sayı)
            whatsapp_from: null            # Varsayılan WhatsApp Business numarası (örn. 90850XXXXXXX)
            auth_base_url: null            # Opsiyonel Auth v3 temel URL geçersiz kılma
            sms_base_url: null             # Opsiyonel SMS v3 temel URL geçersiz kılma
            iys_base_url: null             # Opsiyonel İYS v1 temel URL geçersiz kılma
            whatsapp_base_url: null        # Opsiyonel WhatsApp v1 temel URL geçersiz kılma
            legacy_base_url: null          # Opsiyonel Sesli Mesaj/Faks/Sabit Hat temel URL geçersiz kılma
            timeout: 15.0                  # HTTP zaman aşımı (saniye)
            token_leeway: 300              # JWT süresi dolmadan 300 sn önce yenile

        kampanya:
            sandbox: false
            api_key: '%env(NETGSM_KAMPANYA_API_KEY)%'
            default_sender: '%env(NETGSM_KAMPANYA_SENDER)%'
            default_encoding: TURKISH
            default_iys_filter: BRAND_AND_RETAILER

        sandbox:
            sandbox: true
            username: '8500000000'
            password: 'password001'
            default_sender: 'TESTHEADER'
            default_encoding: TURKISH
```

## Tek Hesap ve Çoklu Hesap Kullanımı

- **Tek hesap (6 servisin tamamı için):** `SmsClientInterface`, `IysClientInterface`, `WhatsAppClientInterface`, `VoiceMessageClientInterface`, `FaxClientInterface` veya `LandlineClientInterface` arayüzlerinden herhangi birini doğrudan enjekte edin. Her biri dinamik vekil (proxy) üzerinden çalışır; Admin Paneli veritabanı değişikliklerini worker yeniden başlatmadan anında yansıtır.
- **Çoklu hesap:** `LiveUX\NetgsmBundle\NetgsmManagerInterface` enjekte edip `$netgsm->sms('kampanya')`, `$netgsm->iys('default')`, `$netgsm->whatsapp('destek')`, `$netgsm->voiceMessage()`, `$netgsm->fax()` veya `$netgsm->landline()` çağırın.

Her hesap kendi izole token önbellek anahtarına (`liveux_netgsm_token_<fingerprint>`), gönderici başlığına, karakter kodlamasına, İYS filtresine ve canlı/sandbox ayarına sahiptir.

> **Netgsm API bilgilerini Admin Panelinden / Veritabanından yönetmek mi istiyorsunuz?**
> Şifreli veritabanı saklama, `AccountConfigProviderInterface` / `WebhookConfigProviderInterface` decorator ve canlı **"Bağlantıyı Test Et"** butonu için [12. Admin Panelinden Dinamik Netgsm Yapılandırması](12-admin-paneli-ve-dinamik-yapilandirma.md) rehberine bakın.
