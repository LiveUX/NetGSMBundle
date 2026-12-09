# 3. Reports, Stats, Inbox, Senders, Blacklist & Balance

## Delivery Reports (`GET /report`)

Query by one or more `jobIds`, by a date window (`startAt` + `stopAt`, max 1-month span), or paginate with `page`:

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

> Query timestamps automatically encode `+` as `%2B` (e.g. `2026-08-01T00%3A00%3A00%2B03%3A00`) and repeat `jobIds` cleanly (`jobIds=a&jobIds=b`) as required by Netgsm API v3.

## Aggregated Job Statistics (`GET /stats`)

```php
$stats = $sms->getStats('17937053582689000017972015', month: '2026-10');

foreach ($stats->stats as $row) {
    // $row->status, $row->failReason, $row->messageCount, $row->totalParts, $row->domestic, $row->chargeDescription
}
```

## Inbound SMS (`GET /inbox`)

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

## Sender Headers (`GET /senders`, `GET/PUT /senders/default`)

```php
$senders = $sms->getSenders();
foreach ($senders->getUsableSenders() as $sender) {
    echo sprintf("%s (%s)\n", $sender->name, $sender->type->value);
}

$currentDefault = $sms->getDefaultSender();
$updatedDefault = $sms->setDefaultSender('MYBRAND');
```

## Templates (`GET /templates`)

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

## Blacklist Management (`GET/POST/DELETE /blacklist`)

```php
use LiveUX\NetgsmBundle\Sms\Request\BlacklistQuery;

// List blacklisted numbers (paginated) or check up to 100 domestic numbers at once
$all = $sms->getBlacklist(new BlacklistQuery(page: 0, pageTotal: 200));
$check = $sms->getBlacklist(new BlacklistQuery(number: ['+905000000001', '05321234567']));

// Add up to 100 numbers per call
$added = $sms->addToBlacklist(['+905321234567']);

// Remove up to 100 numbers per call
$removed = $sms->removeFromBlacklist(['+905321234567']);
```

## Account Balance & Packages (`GET /balance`)

Netgsm supports three balance modes (`stip=1|2|3`) and 12 service group filters (`BalanceServiceGroup`):

```php
use LiveUX\NetgsmBundle\Enum\BalanceServiceGroup;
use LiveUX\NetgsmBundle\Enum\BalanceType;

// stip=3: Remaining packages/campaigns AND trailing TRY credit balance
$balance = $sms->getBalance(BalanceType::ASSETS_AND_CREDIT);
$creditTry = $balance->getCreditAmount(); // float|null (parses "92,150" -> 92.15)
$smsPackage = $balance->findByName('Adet SMS');

// Filter by service group (sms, otp, ses, fax, whatsapp, santral, netsipp, gsm, internet, numara, ai, ucret)
$otpPackages = $sms->getBalance(BalanceType::ASSETS, BalanceServiceGroup::OTP);

// stip=2: Single-line summary (credit, SMS unit count, or postpaid "0")
$summary = $sms->getBalanceSummary();
```
