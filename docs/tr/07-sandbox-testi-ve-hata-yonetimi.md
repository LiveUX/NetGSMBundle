# 7. Sandbox Testi ve Hata Yönetimi

## Resmi Netgsm Sandbox v3 Test Ortamı

Bir hesapta `sandbox: true` ayarlandığında Auth v3 ve SMS v3 trafiği resmi test sunucularına yönlendirilir:
- Auth API: `https://ext-sandbox.netgsm.com.tr/auth/v3`
- SMS API: `https://ext-sandbox.netgsm.com.tr/sms/v3`

> **Diğer API'ler için Sandbox Koruması:** Netgsm'nin İYS, WhatsApp, Sesli Mesaj, Faks ve Sabit Telefon için herkese açık Sandbox sunucusu bulunmaz. Test profilinden yanlışlıkla canlı trafik gitmesini önlemek için `sandbox: true` olan bir hesapta bu istemciler çağrıldığında, ilgili `*_base_url` (`iys_base_url`, `whatsapp_base_url` veya `legacy_base_url`) açıkça tanımlanmamışsa `ConfigurationException` fırlatılır.

**Sandbox ortamında hiçbir koşulda gerçek SMS gönderilmez ve ücretlendirilmez.** İstek doğrulama kuralları ve hata kodları canlı API ile birebir aynıdır; yanıtlar sabit örnek veriler döner (`TESTHEADER`, şablon ID `1`, `125,500` TL bakiye vb.).

### Resmi Netgsm Sandbox Demo Hesapları

| Kullanıcı Adı | Şifre | Davranış |
| :--- | :--- | :--- |
| `8500000000` | `password001` | Tüm uç noktalar başarılı yanıt verir (geliştirme ve CI için önerilen) |
| `8500000001` | `password002` | Gönderim ve gelen kutusunda `403 FORBIDDEN` (hizmet aktivasyonu yok) |
| `8500000003` | `password004` | Çoğu uç noktada `403 FORBIDDEN` (menü yetkisi olmayan alt kullanıcı) |
| `8500000002` | `password003` | Kimlik doğrulama hatası (`ip_not_allowed`) |
| `8500000004` | `password005` | Kimlik doğrulama hatası (`api_access_denied`) |
| `8500000005` | `password006` | Kimlik doğrulama hatası (`account_inactive`) |

## İstisna (Exception) Hiyerarşisi

Bundle tarafından fırlatılan tüm istisnalar `LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface` arayüzünü uygular:

```text
NetgsmExceptionInterface
└── NetgsmException
    ├── ConfigurationException          (eksik hesap, kimlik bilgisi veya varsayılan başlık)
    ├── InvalidPhoneNumberException     (hatalı SMS veya OTP telefon biçimi)
    ├── WebhookAuthenticationException  (webhook gizli başlık uyuşmazlığı)
    ├── TransportException              (ağ, zaman aşımı veya bozuk JSON hatası)
    ├── AuthenticationException         (Authorization API v3 RFC 9457 Problem veya tüm API'lerde HTTP 401)
    └── ApiException                    (SMS v3, İYS v1, WhatsApp, Sesli Mesaj, Faks ve Sabit Hat API hataları)
        ├── ValidationException         (400 / 422: INVALID_REQUEST, REJECTED_HEADER, REJECTED_IYS, NO_DELIVERABLE_MESSAGES)
        ├── InsufficientCreditException (422: INSUFFICIENT_CREDIT)
        ├── RateLimitException          (429: RATE_LIMITED — $retryAfter ve $rateLimit alanlarını inceleyin)
        ├── ForbiddenException          (403: FORBIDDEN, E_SIGNATURE_REQUIRED)
        ├── NotFoundException           (404: NOT_FOUND)
        └── ConflictException           (409: ALREADY_EXISTS)
```

## Örnek Hata Yönetimi

```php
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\InsufficientCreditException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\ValidationException;

try {
    $response = $sms->sendText($telefon, $mesaj);
} catch (InsufficientCreditException $e) {
    // Yöneticiye düşük bakiye uyarısı gönderin; destek talepleri için $e->requestId değerini loglayın
} catch (RateLimitException $e) {
    // $e->retryAfter ?? 5 saniye bekleyip tekrar deneyin
} catch (ValidationException $e) {
    foreach ($e->violations as $violation) {
        // $violation->field, $violation->message
    }
    foreach ($e->rejectedItems as $item) {
        // $item->index, $item->recipient, $item->reason
    }
} catch (AuthenticationException $e) {
    if ($e->isInvalidRefreshToken()) {
        // API anahtarı geçersizleşmiş; Netgsm Portaldan yeni API anahtarı alın
    }
}
```
