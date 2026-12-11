# 5. Webhook'lar ve Symfony Olayları (Events)

## Netgsm SMS, İYS, WhatsApp ve Sesli Mesaj Webhook'larını Karşılama

### Adım 1: Webhook Alıcısını ve Güvenlik Başlıklarını / Sorgu Token'larını Etkinleştirin

Webhook uç noktaları **varsayılan olarak fail-closed (güvenli kapalı)** çalışır: eşleşen gizli doğrulama anahtarı tanımlanmadıkça gelen istekler reddedilir (yerel test için açıkça `allow_unauthenticated: true` verilebilir).

Her `*_header` seçeneği sabit zamanlı (`hash_equals()`) doğrulanan iki biçimi destekler:
- `"Header-Adi: gizliDeger"` — tekil HTTP başlığını doğrular (SMS v3 ve WhatsApp webhook'ları için önerilir)
- `"query:param=gizliDeger"` — tekil URL sorgu parametresini doğrular (özel başlık gönderemeyen Netgsm Sesli Mesaj `<url>` ve İYS `webhookUrl` geri bildirimlerinde `allow_unauthenticated: false` güvenliğini korur)

```yaml
# config/packages/liveux_netgsm.yaml
liveux_netgsm:
    webhooks:
        enabled: true
        allow_unauthenticated: false
        trusted_ips: []             # Opsiyonel IPv4/IPv6 veya CIDR izin listesi (örn. ['185.88.7.0/24']) -> eşleşmezse 403 döner
        max_payload_bytes: 1048576  # Azami istek gövdesi boyutu (bayt, varsayılan 1 MB) -> aşılırsa 413 döner
        # Tek satır ASCII "Header-Adi: gizliDeger" (veya sadece URL kabul eden callback'ler için "query:param=gizliDeger")
        report_header: '%env(NETGSM_WEBHOOK_REPORT_HEADER)%'     # Örn: "X-Netgsm-Secret: gizliAnahtar123"
        inbox_header: '%env(NETGSM_WEBHOOK_INBOX_HEADER)%'
        whatsapp_header: '%env(NETGSM_WEBHOOK_WHATSAPP_HEADER)%' # Örn: "X-WA-Secret: ..." veya "query:token=..."
        voice_header: '%env(NETGSM_WEBHOOK_VOICE_HEADER)%'       # Örn: "query:token=sesliGizliAnahtar123"
        iys_header: '%env(NETGSM_WEBHOOK_IYS_HEADER)%'           # Örn: "query:token=iysGizliAnahtar123"
```

> **Sorgu anahtarı ipucu:** URL-güvenli anahtarlar kullanın (harf, rakam, `-`, `_`). URL'deki ham `+` karakteri `+` olarak karşılaştırılır (base64 anahtarlar sorunsuz çalışır); anahtarınız boşluk içeriyorsa callback URL'sini oluştururken boşluğu `+` yerine `%20` olarak kodlayın.

> Webhook güvenlik başlıklarını Admin Panelinden / veritabanından yönetmek isterseniz `LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface` servisini dekore edebilirsiniz.

### Adım 2: Bundle Rotalarını Bağlayın

```yaml
# config/routes/liveux_netgsm.yaml
liveux_netgsm_webhooks:
    resource: '@NetgsmBundle/config/routes.php'
    prefix: /webhooks/netgsm
```

Açılan 5 yerleşik webhook uç noktası:
- `POST /webhooks/netgsm/report` (`liveux_netgsm_webhook_report`) — SMS iletim raporları
- `POST /webhooks/netgsm/inbox` (`liveux_netgsm_webhook_inbox`) — Gelen SMS yanıtları (`X-Correlation-Id` yakalanır)
- `POST /webhooks/netgsm/whatsapp` (`liveux_netgsm_webhook_whatsapp`) — WhatsApp giden/durum/gelen mesaj bildirimleri
- `POST /webhooks/netgsm/voice` (`liveux_netgsm_webhook_voice`) — Sesli Mesaj arama durumu ve DTMF tuşlama bildirimleri
- `POST /webhooks/netgsm/iys` (`liveux_netgsm_webhook_iys`) — İYS toplu yükleme sonuçları ve vatandaş kaynaklı izin değişiklikleri

### Adım 3: Herkese Açık HTTPS Adreslerinizi Netgsm'e Kaydedin

```bash
php bin/console liveux:netgsm:webhooks report register \
    --url="https://ornek.com/webhooks/netgsm/report" \
    --header="X-Netgsm-Secret: gizliAnahtar123"

php bin/console liveux:netgsm:webhooks inbox register \
    --url="https://ornek.com/webhooks/netgsm/inbox" \
    --header="X-Netgsm-Secret: gizliAnahtar123"
```

> Netgsm her hesap için 1 iletim raporu ve 1 gelen SMS webhook'una izin verir. Var olan kaydı değiştirmek için önce `delete` çalıştırmanız gerekir (aksi halde `409 ALREADY_EXISTS` döner). İYS webhook URL'si `$netgsm->iys()->saveWebhook('https://ornek.com/webhooks/netgsm/iys?token=...')`, WhatsApp webhook URL'si Netgsm WhatsApp panelinden, Sesli Mesaj callback URL'si ise her gönderimde `StartVoiceMessageRequest::$webhookUrl` ile tanımlanır.

### Adım 4: Webhook Olaylarını Dinleyin

`WebhookController`, gizli başlığı / sorgu parametresini sabit zamanlı `hash_equals()` ile doğrular; Netgsm'in ham webhook kodlarını ve durumlarını tipli enum'lara çevirip Symfony olaylarını tetikler:

```php
use LiveUX\NetgsmBundle\Event\DeliveryReportWebhookEvent;
use LiveUX\NetgsmBundle\Event\InboundSmsWebhookEvent;
use LiveUX\NetgsmBundle\Event\IysWebhookEvent;
use LiveUX\NetgsmBundle\Event\VoiceMessageWebhookEvent;
use LiveUX\NetgsmBundle\Event\WhatsAppWebhookEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final class NetgsmWebhookListener
{
    #[AsEventListener]
    public function onDeliveryReport(DeliveryReportWebhookEvent $event): void
    {
        foreach ($event->payload->entries as $entry) {
            // $entry->jobId, $entry->number, $entry->isDelivered()
            // $entry->status (DeliveryStatus), $entry->operator (Operator), $entry->failReason (?FailReason)
            // $entry->deliveredAt (?DateTimeImmutable Europe/Istanbul), $entry->referenceId
        }
    }

    #[AsEventListener]
    public function onInboundSms(InboundSmsWebhookEvent $event): void
    {
        $msg = $event->payload;
        // $msg->messageId, $msg->sourceNumber, $msg->content, $msg->subscriberNumber, $msg->receivedAt, $msg->correlationId
    }

    #[AsEventListener]
    public function onIys(IysWebhookEvent $event): void
    {
        foreach ($event->payload->entries as $entry) {
            // $entry->recipient, $entry->status (?ConsentStatus), $entry->type (?ConsentType)
            // $entry->isSuccess(), $entry->isCitizenInitiated(), $entry->source (?ConsentSource), $entry->rawSource
        }
    }

    #[AsEventListener]
    public function onWhatsApp(WhatsAppWebhookEvent $event): void
    {
        $p = $event->payload;
        // $p->kind ('sent' | 'status' | 'inbound'), $p->id, $p->status?->value, $p->textBody, $p->getButtonText()
    }

    #[AsEventListener]
    public function onVoiceMessage(VoiceMessageWebhookEvent $event): void
    {
        $p = $event->payload;
        // $p->bulkId, $p->state (?VoiceCallStatus), $p->billableSeconds
        // $p->hasKeyPress(), $p->isKeyTimeout(), $p->pushButton (?string: '0'..'9', '*', '#', zaman aşımında '-1', erken kapanmada null)
    }
}
```

## Tüm 9 Yaşam Döngüsü ve Webhook Olayı

| Olay Sınıfı | Ne Zaman Tetiklenir | Temel Alanlar |
| :--- | :--- | :--- |
| `BeforeSmsSendEvent` | `POST /send`, `/send/otp`, `/send/template`, `/directory/send` hemen öncesinde | `$account`, `$sandbox`, `$operation`, `$request`, `getPayload()` / `setPayload()` |
| `SmsSentEvent` | Netgsm `202 Accepted` döndüğünde | `$account`, `$sandbox`, `$operation`, `$jobId`, `$request`, `$response` |
| `SmsSendFailedEvent` | Gönderim sırasında `NetgsmExceptionInterface` oluştuğunda | `$account`, `$sandbox`, `$operation`, `$request`, `$exception` |
| `TokenRefreshedEvent` | `TokenManager` yeni Bearer token aldığında / yenilediğinde | `$account`, `$sandbox`, `$grantType`, `$expiresIn`, `$expiresAt`, `$scope`, `$userId`, `$subUserId` |
| `DeliveryReportWebhookEvent` | Doğrulanmış iletim raporu webhook POST isteği geldiğinde | `$payload` (`DeliveryReportWebhookPayload`), `$httpRequest` |
| `InboundSmsWebhookEvent` | Doğrulanmış gelen SMS webhook POST isteği geldiğinde | `$payload` (`InboundSmsWebhookPayload`), `$httpRequest` |
| `IysWebhookEvent` | Doğrulanmış İYS webhook POST isteği geldiğinde | `$payload` (`IysWebhookPayload`), `$httpRequest` |
| `WhatsAppWebhookEvent` | Doğrulanmış WhatsApp webhook POST isteği geldiğinde | `$payload` (`WhatsAppWebhookPayload`), `$httpRequest` |
| `VoiceMessageWebhookEvent` | Doğrulanmış Sesli Mesaj webhook POST isteği geldiğinde | `$payload` (`VoiceMessageWebhookPayload`), `$httpRequest` |
