# 9. WhatsApp Business API v1

Netgsm's **WhatsApp Business API v1** (`https://whatsappapi.netgsm.com.tr/v1/netgsm/whatsapp`) authenticates via HTTP Basic Auth (`username` & `password` on your account profile) and supports all 18 endpoints plus incoming/status webhooks.

## Configuration

```yaml
liveux_netgsm:
    webhooks:
        enabled: true
        allow_unauthenticated: false # Fail-closed by default; set whatsapp_header ("X-WA-Secret: ..." or "query:token=...")
        whatsapp_header: '%env(default::NETGSM_WEBHOOK_WHATSAPP_HEADER)%'
    accounts:
        default:
            username: '%env(NETGSM_USERNAME)%'
            password: '%env(NETGSM_PASSWORD)%'
            whatsapp_from: '90850XXXXXXX' # Optional; set as default sender when multiple numbers are linked
```

Inject `LiveUX\NetgsmBundle\WhatsApp\WhatsAppClientInterface` or call `$netgsm->whatsapp('account')`.

## Sending Messages

### Text & Template Messages

```php
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppTemplateRequest;

// Free-form text (within 24-hour customer reply window)
$res = $whatsapp->sendText('905321234567', 'Merhaba, siparişiniz hazır.');

// Approved template with positional or named parameters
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

// Built-in Netgsm OTP authentication template (`netgsm_verify_code`)
$otp = $whatsapp->sendOtp('905321234567', '482913');
```

### Media (Image, Video, Document, Audio), Location, Reactions & Read Receipts

```php
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMediaType;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppLocationRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppMediaRequest;

// Upload local image via multipart/form-data
$whatsapp->sendMedia(new SendWhatsAppMediaRequest(
    to: '905321234567',
    mediaType: WhatsAppMediaType::IMAGE,
    filePath: '/path/to/campaign.png',
    caption: 'Yeni kampanya!',
));

// Send PDF document by public HTTPS URL
$whatsapp->sendMedia(new SendWhatsAppMediaRequest(
    to: '905321234567',
    mediaType: WhatsAppMediaType::DOCUMENT,
    link: 'https://example.com/invoice.pdf',
));

// Location, emoji reaction, read receipt, and 2FA PIN
$whatsapp->sendLocation(new SendWhatsAppLocationRequest('905321234567', 41.04, 29.00, 'Netgsm', 'İstanbul'));
$whatsapp->replyReaction('905321234567', 'wamid.HBg...', '👍');
$whatsapp->markAsRead('wamid.HBg...');
$whatsapp->setTwoStepVerificationPin('246810');
```

## Conversation History, Templates & Business Profile

```php
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppTemplateCategory;
use LiveUX\NetgsmBundle\WhatsApp\Request\CreateWhatsAppTemplateRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\UpdateWhatsAppProfileRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\WhatsAppMessageListQuery;

$history = $whatsapp->listMessages(new WhatsAppMessageListQuery(number: '905321234567', page: 1, limit: 20));
// Note: Netgsm's WhatsApp message history returns timestamps in `YYYY-DD-MM HH:mm:ss` format.
// Use $msg->getCreatedAt(), $msg->getUpdatedAt(), and $msg->getViewAt() for safely parsed Turkey-time DateTimeImmutable objects.
$templates = $whatsapp->listTemplates();
$created = $whatsapp->createTemplate(new CreateWhatsAppTemplateRequest(
    name: 'order_shipped',
    category: WhatsAppTemplateCategory::UTILITY,
    language: 'tr',
    components: [['type' => 'BODY', 'text' => 'Siparişiniz kargolandı: {{1}}']],
));
$whatsapp->updateTemplate($created->id, [['type' => 'BODY', 'text' => 'Siparişiniz yola çıktı: {{1}}']]);
$whatsapp->removeTemplate('order_shipped');

$profile = $whatsapp->getBusinessProfile();
$whatsapp->updateBusinessProfile(new UpdateWhatsAppProfileRequest(about: '24/7 Support', email: 'support@example.com'));
$whatsapp->uploadProfileImage('/path/to/logo.png');
```

## Receiving WhatsApp Webhooks (`POST /webhooks/netgsm/whatsapp`)

Mount `@NetgsmBundle/config/routes.php` with `prefix: /webhooks/netgsm` in `config/routes/liveux_netgsm.yaml` (see [5. Webhooks & Symfony Events](05-webhooks-and-events.md)), enable `liveux_netgsm.webhooks.enabled: true`, and configure `whatsapp_header` (`"X-WA-Secret: ..."` or `"query:token=..."` if the WhatsApp panel only accepts a URL with a query parameter). Then configure `https://your-domain.com/webhooks/netgsm/whatsapp?token=...` in **Netgsm Portal → WhatsApp → Ayarlar → Yeni Webhook Ekle** and listen for `WhatsAppWebhookEvent`:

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
