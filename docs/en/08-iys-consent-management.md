# 8. IYS Consent Management (`IYS API v1`)

Netgsm's **İleti Yönetim Sistemi (IYS) API v1** (`https://ext-api.netgsm.com.tr/iys/v1`) reuses the exact same **Bearer JWT** `TokenManager` as SMS API v3 — including PSR-6 caching, `symfony/lock` coordination, and single `401` auto-retry.

## Configuration

Set an optional default `iys_brand_code` on your account profile so you don't need to repeat it on every call. If your Netgsm sub-user has a separate IYS API key or custom OAuth scope, you can also configure `iys_api_key` and `iys_scope` (defaults to `'iys'`):

```yaml
liveux_netgsm:
    accounts:
        default:
            api_key: '%env(NETGSM_API_KEY)%'
            iys_api_key: '%env(default::NETGSM_IYS_API_KEY)%' # Optional; falls back to api_key
            iys_scope: 'iys'                                  # Optional; defaults to 'iys'
            iys_brand_code: 123456
```

Inject either `LiveUX\NetgsmBundle\Iys\IysClientInterface` (default account) or `LiveUX\NetgsmBundle\NetgsmManagerInterface` (`$netgsm->iys('account')`).

## Single & Bulk Consent Search (`GET /iys/v1/consents`)

### Single Recipient Lookup

```php
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\Iys\IysClientInterface;

$response = $iys->searchConsent(
    recipient: '+905321234567',
    recipientType: RecipientType::BIREYSEL,
    type: ConsentType::MESAJ,
);

$entry = $response->consents[0] ?? null;
if ($entry !== null && $entry->isApproved()) {
    // Recipient has active ONAY consent
}
```

### Bulk Lookup (Up to 1,000 Recipients)

```php
use LiveUX\NetgsmBundle\Iys\Request\ConsentQueryItem;
use LiveUX\NetgsmBundle\Iys\Request\SearchConsentsRequest;

$response = $iys->searchConsents(new SearchConsentsRequest(
    items: [
        new ConsentQueryItem('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ),
        new ConsentQueryItem('customer@example.com', RecipientType::BIREYSEL, ConsentType::EPOSTA),
    ],
));

foreach ($response->consents as $consent) {
    // $consent->isFound(), $consent->isApproved(), $consent->errorCode (0 = OK, 81 = not found)
}
```

## Saving Consents (`POST /iys/v1/consents`, Up to 500 Records)

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentSource;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentStatus;
use LiveUX\NetgsmBundle\Iys\Request\ConsentRecord;
use LiveUX\NetgsmBundle\Iys\Request\SaveConsentsRequest;

$saved = $iys->saveConsents(new SaveConsentsRequest(
    permissions: [
        new ConsentRecord(
            recipient: '+905321234567',
            recipientType: RecipientType::BIREYSEL,
            type: ConsentType::MESAJ,
            source: ConsentSource::HS_WEB,
            status: ConsentStatus::ONAY,
            consentDate: new DateTimeImmutable('now'),
        ),
    ],
    refId: 'signup-batch-42',
));

if ($saved->hasRejections()) {
    foreach ($saved->rejectedItems as $rejected) {
        // $rejected->index, $rejected->field, $rejected->message
    }
}
```

## Registering & Receiving the IYS Webhook (`POST /iys/v1/webhooks` & `POST /webhooks/netgsm/iys`)

```php
$hook = $iys->saveWebhook('https://example.com/webhooks/netgsm/iys?token=myIysSecret123');
echo $hook->uid;
```

Enable `liveux_netgsm.webhooks.enabled: true` with `iys_header: 'query:token=myIysSecret123'` to receive `IysWebhookEvent` callbacks for both asynchronous consent batches and citizen-initiated `ONAY`/`RET` changes (`IYS_3338`, `IYS_WEB`, `IYS_MOBIL`, etc.; see [5. Webhooks & Symfony Events](05-webhooks-and-events.md)).

## CLI Command

```bash
php bin/console liveux:netgsm:iys-search +905321234567 --brand-code=123456 --type=MESAJ --recipient-type=BIREYSEL
```
