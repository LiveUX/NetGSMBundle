# 9. WhatsApp Business API v1

Netgsm **WhatsApp Business API v1** (`https://whatsappapi.netgsm.com.tr/v1/netgsm/whatsapp`), hesap profilindeki `username` ve `password` bilgileriyle HTTP Basic Auth üzerinden kimlik doğrular; tüm 18 uç noktayı ve webhook bildirimlerini destekler.

## Yapılandırma

```yaml
liveux_netgsm:
    webhooks:
        enabled: true
        allow_unauthenticated: false # Varsayılan olarak fail-closed; whatsapp_header tanımlayın ("X-WA-Secret: ..." veya "query:token=...")
        whatsapp_header: '%env(default::NETGSM_WEBHOOK_WHATSAPP_HEADER)%'
    accounts:
        default:
            username: '%env(NETGSM_USERNAME)%'
            password: '%env(NETGSM_PASSWORD)%'
            whatsapp_from: '90850XXXXXXX' # Birden fazla numara bağlıysa varsayılan gönderen
```

`LiveUX\NetgsmBundle\WhatsApp\WhatsAppClientInterface` servisini doğrudan enjekte edebilir veya `$netgsm->whatsapp('hesap')` çağırabilirsiniz.

## Mesaj Gönderme

### Metin, Şablon ve OTP Doğrulama

```php
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppTemplateRequest;

// Serbest metin (son 24 saat içinde yazan kullanıcıya)
$res = $whatsapp->sendText('905321234567', 'Merhaba, siparişiniz hazır.');

// Onaylı şablon mesajı
$res = $whatsapp->sendTemplate(new SendWhatsAppTemplateRequest(
    to: '905321234567',
    template: 'siparis_hazir',
    language: 'tr',
    components: [
        [
            'type' => 'body',
            'parameters' => [
                ['type' => 'text', 'text' => 'Mehmet'],
            ],
        ],
    ],
));

// Netgsm hazır OTP şablonu (`netgsm_verify_code`) ile doğrulama kodu
$otp = $whatsapp->sendOtp('905321234567', '482913');
```

### Medya (Görsel, Video, Belge, Ses), Konum, Tepki ve Okundu İşaretleme

```php
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMediaType;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppLocationRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppMediaRequest;

// Yerel dosyadan multipart/form-data gönderim
$whatsapp->sendMedia(new SendWhatsAppMediaRequest(
    to: '905321234567',
    mediaType: WhatsAppMediaType::IMAGE,
    filePath: '/yol/kampanya.png',
    caption: 'Yeni kampanyamız!',
));

// Herkese açık HTTPS URL ile PDF gönderimi
$whatsapp->sendMedia(new SendWhatsAppMediaRequest(
    to: '905321234567',
    mediaType: WhatsAppMediaType::DOCUMENT,
    link: 'https://ornek.com/fatura.pdf',
));

// Konum, emoji tepkisi, okundu işareti ve 2FA PIN
$whatsapp->sendLocation(new SendWhatsAppLocationRequest('905321234567', 41.04, 29.00, 'Netgsm', 'İstanbul'));
$whatsapp->replyReaction('905321234567', 'wamid.HBg...', '👍');
$whatsapp->markAsRead('wamid.HBg...');
$whatsapp->setTwoStepVerificationPin('246810');
```

## Mesaj Geçmişi, Şablon Yönetimi ve İşletme Profili

```php
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppTemplateCategory;
use LiveUX\NetgsmBundle\WhatsApp\Request\CreateWhatsAppTemplateRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\UpdateWhatsAppProfileRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\WhatsAppMessageListQuery;

$gecmis = $whatsapp->listMessages(new WhatsAppMessageListQuery(number: '905321234567', page: 1, limit: 20));
// Not: Netgsm WhatsApp mesaj geçmişi tarihleri `YYYY-DD-MM HH:mm:ss` biçiminde döner.
// Güvenli Türkiye saati DateTimeImmutable nesneleri için $msg->getCreatedAt(), $msg->getUpdatedAt() ve $msg->getViewAt() metotlarını kullanın.
$sablonlar = $whatsapp->listTemplates();
$yeni = $whatsapp->createTemplate(new CreateWhatsAppTemplateRequest(
    name: 'siparis_kargo',
    category: WhatsAppTemplateCategory::UTILITY,
    language: 'tr',
    components: [['type' => 'BODY', 'text' => 'Siparişiniz kargolandı: {{1}}']],
));
$whatsapp->updateTemplate($yeni->id, [['type' => 'BODY', 'text' => 'Siparişiniz yola çıktı: {{1}}']]);
$whatsapp->removeTemplate('siparis_kargo');

$profil = $whatsapp->getBusinessProfile();
$whatsapp->updateBusinessProfile(new UpdateWhatsAppProfileRequest(about: '7/24 Destek', email: 'destek@ornek.com'));
$whatsapp->uploadProfileImage('/yol/logo.png');
```

## WhatsApp Webhook Alıcısı (`POST /webhooks/netgsm/whatsapp`)

`config/routes/liveux_netgsm.yaml` dosyasında `@NetgsmBundle/config/routes.php` rotalarını `prefix: /webhooks/netgsm` ile bağlayın (bkz. [5. Webhook'lar ve Symfony Olayları](05-webhooklar-ve-olaylar.md)), `liveux_netgsm.webhooks.enabled: true` yapın ve `whatsapp_header` değerini tanımlayın (`"X-WA-Secret: ..."` veya panel yalnızca URL kabul ediyorsa `"query:token=..."`). Ardından Netgsm Portalında **WhatsApp → Ayarlar → Yeni Webhook Ekle** ekranına `https://alanadiniz.com/webhooks/netgsm/whatsapp?token=...` adresini tanımlayın ve `WhatsAppWebhookEvent` olayını dinleyin:

```php
use LiveUX\NetgsmBundle\Event\WhatsAppWebhookEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
public function onWhatsAppWebhook(WhatsAppWebhookEvent $event): void
{
    $p = $event->payload;
    if ($p->isStatusUpdate()) {
        // $p->id, $p->status?->value ('sent' | 'delivered' | 'read' | 'failed'), $p->recipientUserId, $p->getErrors()
    } elseif ($p->isInbound()) {
        // $p->from, $p->fromUserId, $p->messageType, $p->textBody, $p->getButtonText(), $p->getButtonPayload()
    }
}
```
