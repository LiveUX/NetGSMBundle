# 8. İYS İzin Yönetimi (`İYS API v1`)

Netgsm **İleti Yönetim Sistemi (İYS) API v1** (`https://ext-api.netgsm.com.tr/iys/v1`), SMS API v3 ile aynı **Bearer JWT** `TokenManager` altyapısını kullanır (PSR-6 önbellek, `symfony/lock` dağıtık kilitleme ve tek seferlik `401` yenileme dahil).

## Yapılandırma

Hesap profilinde varsayılan `iys_brand_code` tanımlarsanız her çağrıda marka kodunu tekrar geçmeniz gerekmez. İYS için ayrı bir API anahtarınız veya özel OAuth kapsamınız varsa opsiyonel `iys_api_key` ve `iys_scope` (varsayılan `'iys'`) alanlarını da belirtebilirsiniz:

```yaml
liveux_netgsm:
    accounts:
        default:
            api_key: '%env(NETGSM_API_KEY)%'
            iys_api_key: '%env(default::NETGSM_IYS_API_KEY)%' # Opsiyonel; boşsa api_key kullanılır
            iys_scope: 'iys'                                  # Opsiyonel; varsayılan 'iys'
            iys_brand_code: 123456
```

Tek hesap için `LiveUX\NetgsmBundle\Iys\IysClientInterface`, çoklu hesap için `NetgsmManagerInterface` (`$netgsm->iys('hesap')`) enjekte edebilirsiniz.

## Tekil ve Çoklu İzin Sorgulama (`GET /iys/v1/consents`)

### Tekil Sorgu

```php
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\Iys\IysClientInterface;

$response = $iys->searchConsent(
    recipient: '+905321234567',
    recipientType: RecipientType::BIREYSEL,
    type: ConsentType::MESAJ,
);

$kayit = $response->consents[0] ?? null;
if ($kayit !== null && $kayit->isApproved()) {
    // Alıcının aktif ONAY izni bulunuyor
}
```

### Çoklu Sorgu (En Fazla 1.000 Alıcı)

```php
use LiveUX\NetgsmBundle\Iys\Request\ConsentQueryItem;
use LiveUX\NetgsmBundle\Iys\Request\SearchConsentsRequest;

$response = $iys->searchConsents(new SearchConsentsRequest(
    items: [
        new ConsentQueryItem('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ),
        new ConsentQueryItem('musteri@ornek.com', RecipientType::BIREYSEL, ConsentType::EPOSTA),
    ],
));

foreach ($response->consents as $izin) {
    // $izin->isFound(), $izin->isApproved(), $izin->errorCode (0 = başarılı, 81 = bulunamadı)
}
```

## İzin Kaydetme (`POST /iys/v1/consents`, En Fazla 500 Kayıt)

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
    refId: 'uyelik-42',
));

if ($saved->hasRejections()) {
    foreach ($saved->rejectedItems as $reddedilen) {
        // $reddedilen->index, $reddedilen->field, $reddedilen->message
    }
}
```

## İYS Webhook Kaydetme ve Karşılama (`POST /iys/v1/webhooks` & `POST /webhooks/netgsm/iys`)

```php
$hook = $iys->saveWebhook('https://ornek.com/webhooks/netgsm/iys?token=iysGizliAnahtar123');
echo $hook->uid;
```

`liveux_netgsm.webhooks.enabled: true` ve `iys_header: 'query:token=iysGizliAnahtar123'` tanımlayarak hem asenkron izin yükleme sonuçlarını hem de vatandaş kaynaklı `ONAY`/`RET` değişikliklerini (`IYS_3338`, `IYS_WEB`, `IYS_MOBIL` vb.) `IysWebhookEvent` ile dinleyebilirsiniz (bkz. [5. Webhook'lar ve Symfony Olayları](05-webhooklar-ve-olaylar.md)).

## CLI Komutu

```bash
php bin/console liveux:netgsm:iys-search +905321234567 --brand-code=123456 --type=MESAJ --recipient-type=BIREYSEL
```
