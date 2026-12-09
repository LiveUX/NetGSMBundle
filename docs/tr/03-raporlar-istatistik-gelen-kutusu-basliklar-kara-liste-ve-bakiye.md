# 3. Raporlar, İstatistik, Gelen Kutusu, Başlıklar, Kara Liste ve Bakiye

## İletim Raporları (`GET /report`)

Bir veya birden fazla `jobId`, tarih aralığı (`startAt` + `stopAt`, en fazla 1 ay) ve sayfalama (`page`) ile sorgulanır:

```php
use LiveUX\NetgsmBundle\Sms\Request\ReportQuery;

$report = $sms->getReports(new ReportQuery(
    jobIds: ['17937053582689000017972015'],
    page: 0,
));

foreach ($report->reports as $entry) {
    // $entry->number, $entry->status (?DeliveryStatus), $entry->operator (?Operator)
    // $entry->messageLength, $entry->deliveredAt, $entry->failReason (?FailReason), $entry->referenceId
}
```

> Sorgu tarihlerindeki `+` işareti otomatik olarak `%2B` biçiminde kodlanır ve `jobIds` dizisi Netgsm API v3'ün beklediği gibi tekrarlı parametre (`jobIds=a&jobIds=b`) olarak iletilir.

## Gönderim İstatistikleri (`GET /stats`)

```php
$stats = $sms->getStats('17937053582689000017972015', month: '2026-10');

foreach ($stats->stats as $row) {
    // $row->status, $row->failReason, $row->messageCount, $row->totalParts, $row->domestic, $row->chargeDescription
}
```

## Gelen SMS Kutusu (`GET /inbox`)

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Sms\Request\InboxQuery;

$inbox = $sms->getInbox(new InboxQuery(
    startAt: new DateTimeImmutable('-7 days'),
    stopAt: new DateTimeImmutable('now'),
));

foreach ($inbox->messages as $msg) {
    // $msg->id, $msg->sender, $msg->text, $msg->operator, $msg->receivedAt
}
```

## Gönderici Başlıkları (`GET /senders`, `GET/PUT /senders/default`)

```php
$senders = $sms->getSenders();
foreach ($senders->getUsableSenders() as $sender) {
    echo sprintf("%s (%s)\n", $sender->name, $sender->type->value);
}

$mevcutVarsayilan = $sms->getDefaultSender();
$guncelVarsayilan = $sms->setDefaultSender('MARKAM');
```

## Şablon Listeleme (`GET /templates`)

```php
use LiveUX\NetgsmBundle\Sms\Request\TemplateListQuery;

$list = $sms->getTemplates(new TemplateListQuery(
    includePublic: true,
    type: 'AUTH_OTP',
    page: 0,
    size: 20,
));

foreach ($list->templates as $template) {
    // $template->templateId, $template->content, $template->isPublic, $template->parameters
}
```

## Kara Liste Yönetimi (`GET/POST/DELETE /blacklist`)

```php
use LiveUX\NetgsmBundle\Sms\Request\BlacklistQuery;

// Sayfalı listeleme veya tek seferde en fazla 100 yurt içi numara kontrolü
$liste = $sms->getBlacklist(new BlacklistQuery(page: 0, pageTotal: 200));
$kontrol = $sms->getBlacklist(new BlacklistQuery(number: ['+905000000001', '05321234567']));

// Tek istekte en fazla 100 numara ekleme / silme
$eklenen = $sms->addToBlacklist(['+905321234567']);
$silinen = $sms->removeFromBlacklist(['+905321234567']);
```

## Bakiye ve Kalan Paket Sorgulama (`GET /balance`)

Netgsm üç sorgu kipini (`stip=1|2|3`) ve 12 hizmet grubu filtresini (`BalanceServiceGroup`) destekler:

```php
use LiveUX\NetgsmBundle\Enum\BalanceServiceGroup;
use LiveUX\NetgsmBundle\Enum\BalanceType;

// stip=3: Kalan paketler, kampanyalar VE TL kredi bakiyesi
$bakiye = $sms->getBalance(BalanceType::ASSETS_AND_CREDIT);
$krediTl = $bakiye->getCreditAmount(); // float|null ("92,150" -> 92.15)
$smsPaketi = $bakiye->findByName('Adet SMS');

// Hizmet grubuna göre filtreleme (sms, otp, ses, fax, whatsapp, santral, netsipp, gsm, internet, numara, ai, ucret)
$otpPaketleri = $sms->getBalance(BalanceType::ASSETS, BalanceServiceGroup::OTP);

// stip=2: Tek satırlık özet (kredi, SMS adedi veya faturalı "0")
$ozet = $sms->getBalanceSummary();
```
