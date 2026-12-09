# 2. SMS, OTP, Şablon ve Rehber Gönderimi

Tüm gönderim uç noktaları başarılı kabul durumunda `202 Accepted` döner ve Netgsm `jobId` değerini içeren immutable DTO nesneleri üretir.

## Standart Tekil ve Toplu SMS (`POST /send`)

### Hızlı Tekil SMS

```php
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Sms\SmsClientInterface;

$response = $sms->sendText(
    recipient: '0532 123 45 67', // Otomatik olarak +905321234567 biçimine çevrilir
    text: 'Siparişiniz onaylandı.',
    sender: null,                // null bırakılırsa hesabın default_sender başlığı kullanılır
    encoding: SmsEncoding::TURKISH,
    iysFilter: IysFilter::NONE,
    referenceId: 'siparis-1042',
);

$jobId = $response->jobId;
```

### Aynı Metni Birden Fazla Alıcıya Gönderme

```php
$response = $sms->sendBulk(
    recipients: ['05321234567', '+905331234567', '+491512345678'],
    text: 'Yeni sezon kampanyamız başladı!',
    iysFilter: IysFilter::BRAND_AND_RETAILER,
);
```

### Kişiselleştirilmiş Mesajlar ve Zamanlanmış Gönderim (`SendSmsRequest`)

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Sms\Request\SendSmsRequest;
use LiveUX\NetgsmBundle\Sms\Request\SmsMessageItem;

$request = new SendSmsRequest(
    messages: [
        new SmsMessageItem('05321234567', 'Merhaba Ali, randevunuz yarın 10:00.'),
        new SmsMessageItem('05331234567', 'Merhaba Ayşe, randevunuz yarın 11:30.'),
    ],
    sender: 'MARKAM',
    encoding: SmsEncoding::TURKISH,
    iysFilter: IysFilter::NONE,
    startAt: new DateTimeImmutable('+2 hours'),
    stopAt: new DateTimeImmutable('+6 hours'),
    referenceId: 'randevular-2026-10-01',
);

$response = $sms->send($request);

if ($response->isScheduled()) {
    // Zamanlanmış görev gönderilmeden önce $sms->cancelJob($response->jobId) ile iptal edilebilir
}

if ($response->hasRejections()) {
    foreach ($response->rejectedItems as $rejected) {
        // $rejected->index, $rejected->recipient, $rejected->reason
    }
}
```

## Öncelikli OTP SMS (`POST /send/otp`)

Tek kullanımlık doğrulama şifreleri (OTP) için toplu SMS'ten ayrı, yüksek öncelikli kanal (dakikada 30.000 istek limiti):

- **Sıkı alıcı kuralı:** Yalnızca E.164 Türkiye cep numaraları (`+905XXXXXXXXX`) kabul edilir. `SendOtpRequest`, `05XXXXXXXXX` formatını otomatik dönüştürür; sabit hat veya yurt dışı numaraları `InvalidPhoneNumberException` ile baştan yakalar.
- **Kurumsal OTP:** Hesabınızda kurumsal OTP tanımlıysa hesap ayarında `enterprise_otp: true` veya çağrıda `enterprise: true` vererek `x-client: enterprise` başlığını gönderebilirsiniz.
- **Rapor notu:** Netgsm API v3 gereği OTP raporları toplu gönderimden ayrı tutulur; OTP `jobId` değeri `GET /report` ile sorgulanamaz.

```php
$otp = $sms->sendOtpText('05321234567', 'Dogrulama kodunuz: 849201');
echo $otp->jobId;
```

## Şablon (Template) ile SMS Gönderme (`POST /send/template`)

Tek istekte en fazla 20 şablon kaydı (`GET /templates` ile alınan `templateId` değerleriyle):

```php
use LiveUX\NetgsmBundle\Sms\Request\SendTemplateRequest;
use LiveUX\NetgsmBundle\Sms\Request\TemplateMessageItem;

$response = $sms->sendFromTemplate(new SendTemplateRequest(
    templates: [
        new TemplateMessageItem(
            templateId: 1,
            recipient: '05321234567',
            params: ['name' => 'Etkin', 'code' => '482910'],
        ),
    ],
    referenceId: 'tpl-giris-1',
));
```

## Rehbere SMS Gönderme (`POST /directory/send`)

```php
use LiveUX\NetgsmBundle\Sms\Request\DirectoryContact;
use LiveUX\NetgsmBundle\Sms\Request\SendDirectoryRequest;

$response = $sms->sendToDirectory(new SendDirectoryRequest(
    text: 'Duyuru: Bakım çalışması 02:00-03:00 arasında yapılacaktır.',
    groupIds: [101, 102],
    contacts: [
        new DirectoryContact(number: '+905321234567', name: 'Ali', surname: 'Yılmaz'),
    ],
));

// $response->review -> NONE | ADMIN_APPROVAL | FORBIDDEN_WORD | UNKNOWN
```

## SMS Uzunluğu Hesaplama (`POST /length`)

Gönderim öncesinde Netgsm sunucusunun birebir sayım algoritmasıyla parça (kredi) adedini hesaplar:

```php
$length = $sms->measureLength('Merhaba dünya! 🚀', SmsEncoding::UNICODE);
// $length->parts, $length->length, $length->fits, $length->remainingUntilNextPart
```

## Zamanlanmış Gönderimi İptal Etme (`POST /cancel`)

```php
$cancelled = $sms->cancelJob($response->jobId);
// $cancelled->jobId, $cancelled->cancelledAt
```

## Numara Normalleştirme (`PhoneNumberNormalizer`)

`SmsMessageItem`, `TemplateMessageItem` ve `SendOtpRequest` numaraları otomatik normalleştirir (devre dışı bırakmak için `normalizeRecipient: false` geçebilirsiniz):

| Girdi | `toSmsRecipient()` | `toOtpRecipient()` |
| :--- | :--- | :--- |
| `0532 123 45 67` | `+905321234567` | `+905321234567` |
| `5321234567` | `+905321234567` | `+905321234567` |
| `905321234567` | `+905321234567` | `+905321234567` |
| `+49 151 2345678` | `+491512345678` | `InvalidPhoneNumberException` fırlatır |
| `+902121234567` | `+902121234567` | `InvalidPhoneNumberException` fırlatır |
