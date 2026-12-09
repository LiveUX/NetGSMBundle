# 2. Sending SMS, OTP, Templates & Directory Messages

All outbound send endpoints return `202 Accepted` and hydrate into immutable DTOs containing Netgsm's `jobId`.

## Standard Single & Bulk SMS (`POST /send`)

### Quick Single SMS

```php
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Sms\SmsClientInterface;

$response = $sms->sendText(
    recipient: '0532 123 45 67', // Automatically normalized to +905321234567
    text: 'Siparişiniz onaylandı.',
    sender: null,                // Uses account default_sender when null
    encoding: SmsEncoding::TURKISH,
    iysFilter: IysFilter::NONE,
    referenceId: 'order-1042',
);

$jobId = $response->jobId;
```

### Bulk Identical Message

```php
$response = $sms->sendBulk(
    recipients: ['05321234567', '+905331234567', '+491512345678'],
    text: 'Yeni sezon kampanyamız başladı!',
    iysFilter: IysFilter::BRAND_AND_RETAILER,
);
```

### Full Control & Scheduled Delivery (`SendSmsRequest`)

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Sms\Request\SendSmsRequest;
use LiveUX\NetgsmBundle\Sms\Request\SmsMessageItem;

$request = new SendSmsRequest(
    messages: [
        new SmsMessageItem('05321234567', 'Merhaba Ali, randevunuz yarın 10:00.'),
        new SmsMessageItem('05331234567', 'Merhaba Ayşe, randevunuz yarın 11:30.'),
    ],
    sender: 'MYBRAND',
    encoding: SmsEncoding::TURKISH,
    iysFilter: IysFilter::NONE,
    startAt: new DateTimeImmutable('+2 hours'),
    stopAt: new DateTimeImmutable('+6 hours'),
    referenceId: 'appointments-2026-10-01',
);

$response = $sms->send($request);

if ($response->isScheduled()) {
    // Scheduled job can be cancelled via $sms->cancelJob($response->jobId)
}

if ($response->hasRejections()) {
    foreach ($response->rejectedItems as $rejected) {
        // $rejected->index, $rejected->recipient, $rejected->reason
    }
}
```

## Priority OTP SMS (`POST /send/otp`)

OTP messages travel on Netgsm's dedicated low-latency channel (up to 30,000 requests/minute):

- **Strict recipient rule:** Turkish mobile numbers only in E.164 format (`+905XXXXXXXXX`). `SendOtpRequest` automatically normalizes `05XXXXXXXXX` and rejects landlines/international numbers early via `InvalidPhoneNumberException`.
- **Enterprise OTP:** Set `enterprise_otp: true` on the account profile or pass `enterprise: true` to send the `x-client: enterprise` header.
- **Reporting note:** Per Netgsm API v3, OTP delivery reports are separate and `jobId` cannot be queried on `GET /report`.

```php
$otp = $sms->sendOtpText('05321234567', 'Dogrulama kodunuz: 849201');
echo $otp->jobId;
```

## Template SMS (`POST /send/template`)

Up to 20 template entries per request using IDs from `GET /templates`:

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
    referenceId: 'tpl-login-1',
));
```

## Directory / Address Book SMS (`POST /directory/send`)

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

// Check $response->review (NONE | ADMIN_APPROVAL | FORBIDDEN_WORD | UNKNOWN)
```

## Measuring Exact SMS Length (`POST /length`)

Calculates the exact SMS segment count using Netgsm's own server-side encoder before sending:

```php
$length = $sms->measureLength('Merhaba dünya! 🚀', SmsEncoding::UNICODE);
// $length->parts, $length->length, $length->fits, $length->remainingUntilNextPart
```

## Cancelling a Scheduled Job (`POST /cancel`)

```php
$cancelled = $sms->cancelJob($response->jobId);
// $cancelled->jobId, $cancelled->cancelledAt
```

## Phone Number Normalization (`PhoneNumberNormalizer`)

`SmsMessageItem`, `TemplateMessageItem`, and `SendOtpRequest` normalize numbers automatically (pass `normalizeRecipient: false` to disable):

| Input | `toSmsRecipient()` | `toOtpRecipient()` |
| :--- | :--- | :--- |
| `0532 123 45 67` | `+905321234567` | `+905321234567` |
| `5321234567` | `+905321234567` | `+905321234567` |
| `905321234567` | `+905321234567` | `+905321234567` |
| `+49 151 2345678` | `+491512345678` | throws `InvalidPhoneNumberException` |
| `+902121234567` | `+902121234567` | throws `InvalidPhoneNumberException` |
