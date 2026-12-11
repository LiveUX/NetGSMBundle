# 5. Webhooks & Symfony Events

## Receiving Netgsm SMS, IYS, WhatsApp & Voice Message Webhooks

### Step 1: Enable Webhooks & Configure Secret Headers or Query Tokens

Webhook endpoints are **fail-closed by default**: incoming requests are rejected unless a matching secret is configured (or `allow_unauthenticated: true` is explicitly opted into for local testing).

Each `*_header` option accepts two formats verified in constant time (`hash_equals()`):
- `"Header-Name: secret-value"` — verifies a single incoming HTTP header (recommended for SMS v3 & WhatsApp webhooks)
- `"query:param=secret-value"` — verifies a single URL query parameter (ideal for URL-only callbacks such as Netgsm Voice `<url>` and IYS `webhookUrl`, keeping `allow_unauthenticated: false`)

```yaml
# config/packages/liveux_netgsm.yaml
liveux_netgsm:
    webhooks:
        enabled: true
        allow_unauthenticated: false
        trusted_ips: []             # Optional IPv4/IPv6 or CIDR allowlist (e.g. ['185.88.7.0/24']) -> 403 Forbidden if unmatched
        max_payload_bytes: 1048576  # Max request body size in bytes (default 1 MB) -> 413 Payload Too Large
        # Single printable ASCII "Header-Name: value" line (or "query:param=value" for URL-only callbacks)
        report_header: '%env(NETGSM_WEBHOOK_REPORT_HEADER)%'     # e.g. "X-Netgsm-Secret: mySuperSecretToken123"
        inbox_header: '%env(NETGSM_WEBHOOK_INBOX_HEADER)%'
        whatsapp_header: '%env(NETGSM_WEBHOOK_WHATSAPP_HEADER)%' # e.g. "X-WA-Secret: ..." or "query:token=..."
        voice_header: '%env(NETGSM_WEBHOOK_VOICE_HEADER)%'       # e.g. "query:token=myVoiceSecret123"
        iys_header: '%env(NETGSM_WEBHOOK_IYS_HEADER)%'           # e.g. "query:token=myIysSecret123"
```

> **Query secret tip:** use URL-safe secrets (letters, digits, `-`, `_`). A literal `+` in the URL is compared as `+` (so base64 secrets work); if your secret contains spaces, encode them as `%20` (not `+`) when building the callback URL.

> Need to manage webhook secrets from a database / Admin Panel? Decorate `LiveUX\NetgsmBundle\Config\WebhookConfigProviderInterface`.

### Step 2: Mount the Bundle Routes

```yaml
# config/routes/liveux_netgsm.yaml
liveux_netgsm_webhooks:
    resource: '@NetgsmBundle/config/routes.php'
    prefix: /webhooks/netgsm
```

This exposes all 5 built-in webhook endpoints:
- `POST /webhooks/netgsm/report` (`liveux_netgsm_webhook_report`) — SMS delivery reports
- `POST /webhooks/netgsm/inbox` (`liveux_netgsm_webhook_inbox`) — Inbound SMS replies (`X-Correlation-Id` captured)
- `POST /webhooks/netgsm/whatsapp` (`liveux_netgsm_webhook_whatsapp`) — WhatsApp outbound/status/inbound callbacks
- `POST /webhooks/netgsm/voice` (`liveux_netgsm_webhook_voice`) — Voice Message call status & DTMF callbacks
- `POST /webhooks/netgsm/iys` (`liveux_netgsm_webhook_iys`) — IYS batch submission results & citizen consent changes

### Step 3: Register Your Public HTTPS URLs with Netgsm

```bash
php bin/console liveux:netgsm:webhooks report register \
    --url="https://example.com/webhooks/netgsm/report" \
    --header="X-Netgsm-Secret: mySuperSecretToken123"

php bin/console liveux:netgsm:webhooks inbox register \
    --url="https://example.com/webhooks/netgsm/inbox" \
    --header="X-Netgsm-Secret: mySuperSecretToken123"
```

> Netgsm allows one report webhook and one inbox webhook per account. To replace an existing URL, run `delete` first (`409 ALREADY_EXISTS` otherwise). IYS webhook URLs are registered via `$netgsm->iys()->saveWebhook('https://example.com/webhooks/netgsm/iys?token=...')`, WhatsApp webhook URLs in the Netgsm WhatsApp panel, and Voice Message callback URLs per job via `StartVoiceMessageRequest::$webhookUrl`.

### Step 4: Listen to Webhook Events

`WebhookController` verifies your secret header/query token in constant time (`hash_equals()`), translates Netgsm's raw webhook codes and statuses into typed enums, and dispatches Symfony events:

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
            // $entry->deliveredAt (?DateTimeImmutable in Europe/Istanbul), $entry->referenceId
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
        // $p->hasKeyPress(), $p->isKeyTimeout(), $p->pushButton (?string: '0'..'9', '*', '#', '-1' on timeout, null if hung up early)
    }
}
```

## All 9 Outbound, Auth & Webhook Lifecycle Events

| Event Class | When Dispatched | Key Properties |
| :--- | :--- | :--- |
| `BeforeSmsSendEvent` | Immediately before `POST /send`, `/send/otp`, `/send/template`, `/directory/send` | `$account`, `$sandbox`, `$operation`, `$request`, `getPayload()` / `setPayload()` |
| `SmsSentEvent` | Immediately after Netgsm returns `202 Accepted` | `$account`, `$sandbox`, `$operation`, `$jobId`, `$request`, `$response` |
| `SmsSendFailedEvent` | When a send operation throws any `NetgsmExceptionInterface` | `$account`, `$sandbox`, `$operation`, `$request`, `$exception` |
| `TokenRefreshedEvent` | When `TokenManager` acquires or refreshes a Bearer token | `$account`, `$sandbox`, `$grantType`, `$expiresIn`, `$expiresAt`, `$scope`, `$userId`, `$subUserId` |
| `DeliveryReportWebhookEvent` | When a verified report webhook POST arrives | `$payload` (`DeliveryReportWebhookPayload`), `$httpRequest` |
| `InboundSmsWebhookEvent` | When a verified inbox webhook POST arrives | `$payload` (`InboundSmsWebhookPayload`), `$httpRequest` |
| `IysWebhookEvent` | When a verified IYS webhook POST arrives | `$payload` (`IysWebhookPayload`), `$httpRequest` |
| `WhatsAppWebhookEvent` | When a verified WhatsApp webhook POST arrives | `$payload` (`WhatsAppWebhookPayload`), `$httpRequest` |
| `VoiceMessageWebhookEvent` | When a verified Voice Message webhook POST arrives | `$payload` (`VoiceMessageWebhookPayload`), `$httpRequest` |
