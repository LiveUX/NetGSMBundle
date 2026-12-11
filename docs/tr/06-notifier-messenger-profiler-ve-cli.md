# 6. Symfony Notifier, Messenger, Web Profiler ve CLI Komutları

## Symfony Notifier Köprüsü (`netgsm://`)

`symfony/notifier` kuruluysa `NetgsmTransportFactory` otomatik olarak kaydedilir. `FailoverTransport` / `RoundRobinTransport` ile tam uyumludur (`TransportExceptionInterface` uygular) ve adlı bundle hesaplarını her gönderimde dinamik çözer (Admin Paneli DB değişiklikleri uzun ömürlü worker'larda anında geçerli olur).

### Yapılandırma (`config/packages/notifier.yaml`)

```yaml
framework:
    notifier:
        texter_transports:
            # Seçenek 1 (Önerilen): Bundle hesabını, dinamik Admin Paneli ayarını ve paylaşımlı TokenManager'ı kullanır
            netgsm: 'netgsm://default'
            netgsm_otp: 'netgsm://default?account=sandbox&otp=1'

            # Seçenek 2: DSN içinde doğrudan API anahtarı
            netgsm_inline: 'netgsm://%env(NETGSM_API_KEY)%@default?sender=%env(NETGSM_SENDER)%&encoding=TURKISH'

            # Seçenek 3: DSN içinde Sandbox kullanıcı adı ve şifre
            netgsm_sandbox: 'netgsm://8500000000:password001@default?sender=TESTHEADER&sandbox=1'
```

### `TexterInterface` ile Gönderim

```php
use LiveUX\NetgsmBundle\Bridge\Notifier\NetgsmOptions;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\TexterInterface;

// Standart SMS (POST /send) — encoding, iysFilter, referenceId ve zamanlama destekler
$sent = $texter->send(new SmsMessage(
    phone: '0532 123 45 67',
    subject: 'Siparişiniz kargoya verildi!',
    options: new NetgsmOptions(
        sender: 'TESTHEADER',
        encoding: SmsEncoding::TURKISH,
        iysFilter: IysFilter::NONE,
        referenceId: 'siparis-99',
    ),
));

// Öncelikli OTP SMS (POST /send/otp) — DSN ?otp=1 ayarını miras almak için otp: null bırakın veya otp: true verin
$otpSent = $texter->send(new SmsMessage(
    phone: '0532 123 45 67',
    subject: 'Dogrulama kodunuz: 123456',
    options: new NetgsmOptions(
        sender: 'TESTHEADER',
        otp: true,
        enterpriseOtp: false,
    ),
));

$netgsmJobId = $sent?->getMessageId(); // Notifier Messenger ile asenkron gönderiyorsa null döner
```

## Symfony Messenger Asenkron Desteği

`symfony/messenger` kuruluysa handler sınıfları otomatik bağlanır. Kalıcı veya tekrar gönderimde mükerrer SMS riski taşıyan hatalar (`ValidationException`, `InvalidPhoneNumberException`, `ConfigurationException`, `ForbiddenException`, `NotFoundException`, `ConflictException`, `InsufficientCreditException`, HTTP 504 `QUEUE_UNCONFIRMED`, hesabın gönderimi askıya alındığındaki `RateLimitException` (`isAccountSuspended() === true`) ve tekrar denenemez yetki hataları) otomatik olarak `UnrecoverableMessageHandlingException` ile sarılır. Geçici hatalar (askıya alınmamış `RateLimitException`, tekrar denenebilir `502`/`503 SERVICE_UNAVAILABLE`/`504` yanıtları ve geçici yetki hataları) Symfony 8.1+ sürümlerinde `Retry-After` süresini `retryDelay` olarak aktaran ve `forceRetry: false` ile `max_retries` sınırına uyan `RecoverableMessageHandlingException` ile sarılır; Symfony 6.4–8.0 sürümlerinde ise sonsuz yeniden denemeyi önlemek için doğrudan yeniden fırlatılarak yapılandırılmış Messenger yeniden deneme stratejisine (`max_retries`) bırakılır.

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        routing:
            LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendSmsMessage: async
            LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendOtpMessage: async
            LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendTemplateSmsMessage: async
```

Kuyruğa gönderim (`SendOtpMessage` gecikmeli kuyruklar için opsiyonel `$expiresAt` koruması da sunar):

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendOtpMessage;
use LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendSmsMessage;
use LiveUX\NetgsmBundle\Sms\Request\SendOtpRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendSmsRequest;
use LiveUX\NetgsmBundle\Sms\Request\SmsMessageItem;

$messageBus->dispatch(new SendSmsMessage(
    request: new SendSmsRequest([
        new SmsMessageItem('05321234567', 'Siparişiniz hazırlandı!'),
    ]),
    account: 'default',
));

$messageBus->dispatch(new SendOtpMessage(
    request: new SendOtpRequest('05321234567', 'Dogrulama kodunuz: 482910'),
    account: 'default',
    expiresAt: new DateTimeImmutable('+3 minutes'),
));
```

## Symfony Web Profiler DataCollector & LiveUX Hub

Aktif kernel'da `WebProfilerBundle` kayıtlı ve `kernel.debug = true` olduğunda otomatik etkinleşir, üretimde (`APP_ENV=prod`) ise sıfır bellek ve servis yüküyle otomatik kapanır. `liveux_netgsm.profiler.enabled: true` açıkça ayarlandığında `WebTestCase` içinde `FrameworkBundle` profiler'ı ile de çalışır.

Projede birden fazla LiveUX paketi bulunduğunda `LiveUXHubDataCollector` (`LiveUXProfilerHubPass`), `liveux.profiler_panel` etiketli tüm panelleri tek bir birleşik **LiveUX** Debug Toolbar rozeti ve Profiler sol menüsü altında otomatik toplar.

Symfony Debug Toolbar ve Profiler panelinde tüm 7 Netgsm servisi için:
- Her hesap için `LIVE` / `SANDBOX` etiketi
- Servis grubu (`auth`, `sms`, `iys`, `whatsapp`, `voice`, `fax`, `landline`), HTTP metodu, uç nokta, durum kodu ve ms cinsinden gecikme süresi
- Dönen `jobId`, hata `requestId` ve `RateLimit-*` başlıkları
- `Authorization`, `access_token`, `refresh_token`, `password`, `pin`, webhook başlıkları/sorgu anahtarları, SMS OTP mesaj gövdeleri ve WhatsApp doğrulama şablonu parametrelerinin otomatik maskelenmesi (`VarDumperRedactor` üzerinden Symfony `VarDumper` nesne dökümleri dahil)

## CLI Konsol Komutları (Tüm 9 Komut)

| Komut | Görevi |
| :--- | :--- |
| `php bin/console liveux:netgsm:doctor [--account=...] [--offline]` | Yapılandırma, token alımı, gönderici başlıkları ve bakiye erişimini test eder |
| `php bin/console liveux:netgsm:balance [--account=...] [--stip=1\|2\|3] [--service=sms]` | Kalan paketleri, kampanyaları ve TL kredi bakiyesini listeler |
| `php bin/console liveux:netgsm:senders [--account=...] [--set-default=BASLIK]` | Kayıtlı başlıkları listeler ve varsayılan başlığı günceller |
| `php bin/console liveux:netgsm:send <alici> [mesaj] [--otp] [--enterprise] [--measure-only] [--numeric-sender] [--sender=...] [--encoding=...] [--iys=...]` | Test SMS / OTP gönderir veya `--measure-only` ile parça uzunluğunu ölçer |
| `php bin/console liveux:netgsm:report [--job-id=...] [--start=...] [--stop=...] [--stats] [--month=YYYY-MM]` | İletim raporu (`GET /report`) veya özet istatistik (`GET /stats`) sorgular |
| `php bin/console liveux:netgsm:templates [--private-only] [--type=...] [--search=...] [--content=...]` | Kullanılabilir şablonları ve parametre şemalarını listeler |
| `php bin/console liveux:netgsm:blacklist [--check=...] [--add=...] [--remove=...]` | Kara liste numaralarını sorgular, ekler veya siler |
| `php bin/console liveux:netgsm:webhooks <report\|inbox> <register\|delete> [--url=...] [--header=...]` | Rapor veya gelen kutusu webhook kaydını ekler / siler |
| `php bin/console liveux:netgsm:iys-search <alici> [--brand-code=...] [--recipient-type=BIREYSEL\|TACIR] [--type=MESAJ\|ARAMA\|EPOSTA] [--path=SANTRAL\|SMSAPI\|WEBPORTAL]` | Netgsm İYS API v1 üzerinden ticari ileti izin durumunu sorgular (`GET /iys/v1/consents`) |

> Tüm 9 komut, belirli bir yapılandırılmış Netgsm hesabını hedeflemek için `-a` / `--account=<ad>` seçeneğini destekler.
