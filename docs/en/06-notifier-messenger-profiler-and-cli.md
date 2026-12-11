# 6. Symfony Notifier, Messenger, Web Profiler & CLI Commands

## Symfony Notifier Bridge (`netgsm://`)

Automatically registered when `symfony/notifier` is installed. Supports Symfony Notifier's `FailoverTransport` / `RoundRobinTransport` (throws `NetgsmNotifierTransportException implements TransportExceptionInterface`) and dynamically resolves named bundle accounts on every send (works seamlessly with Admin Panel DB updates in long-running workers).

### Configuration (`config/packages/notifier.yaml`)

```yaml
framework:
    notifier:
        texter_transports:
            # Option 1 (Recommended): Reuse bundle account + dynamic Admin Panel config + shared TokenManager
            netgsm: 'netgsm://default'
            netgsm_otp: 'netgsm://default?account=sandbox&otp=1'

            # Option 2: Standalone inline API key DSN
            netgsm_inline: 'netgsm://%env(NETGSM_API_KEY)%@default?sender=%env(NETGSM_SENDER)%&encoding=TURKISH'

            # Option 3: Standalone Sandbox username:password DSN
            netgsm_sandbox: 'netgsm://8500000000:password001@default?sender=TESTHEADER&sandbox=1'
```

### Sending via `TexterInterface`

```php
use LiveUX\NetgsmBundle\Bridge\Notifier\NetgsmOptions;
use LiveUX\NetgsmBundle\Enum\IysFilter;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\TexterInterface;

// Standard SMS (POST /send) — supports encoding, iysFilter, referenceId, scheduling
$sent = $texter->send(new SmsMessage(
    phone: '0532 123 45 67',
    subject: 'Siparişiniz kargoya verildi!',
    options: new NetgsmOptions(
        sender: 'TESTHEADER',
        encoding: SmsEncoding::TURKISH,
        iysFilter: IysFilter::NONE,
        referenceId: 'order-99',
    ),
));

// Priority OTP SMS (POST /send/otp) — leave otp: null to inherit DSN ?otp=1, or set otp: true explicitly
$otpSent = $texter->send(new SmsMessage(
    phone: '0532 123 45 67',
    subject: 'Dogrulama kodunuz: 123456',
    options: new NetgsmOptions(
        sender: 'TESTHEADER',
        otp: true,
        enterpriseOtp: false,
    ),
));

$netgsmJobId = $sent?->getMessageId(); // null when Notifier dispatches asynchronously via Messenger
```

## Symfony Messenger Async Support

Automatically registered when `symfony/messenger` is installed. Handlers automatically classify permanent or non-idempotent Netgsm errors (`ValidationException`, `InvalidPhoneNumberException`, `ConfigurationException`, `ForbiddenException`, `NotFoundException`, `ConflictException`, `InsufficientCreditException`, HTTP 504 `QUEUE_UNCONFIRMED`, suspended-account `RateLimitException` where `isAccountSuspended()` is `true`, and non-retryable auth failures) as `UnrecoverableMessageHandlingException`. Transient retryable errors (non-suspended `RateLimitException`, retryable `502`/`503 SERVICE_UNAVAILABLE`/`504` responses, transient auth failures) are wrapped in `RecoverableMessageHandlingException` with `Retry-After` as `retryDelay` and `forceRetry: false` on Symfony 8.1+ (bounded by `max_retries`), or rethrown directly on Symfony 6.4–8.0 so the configured Messenger retry strategy bounds retries safely instead of looping infinitely.

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        routing:
            LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendSmsMessage: async
            LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendOtpMessage: async
            LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendTemplateSmsMessage: async
```

Dispatch from anywhere (OTP messages also support an optional `$expiresAt` guard so delayed queues skip expired codes):

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendOtpMessage;
use LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendSmsMessage;
use LiveUX\NetgsmBundle\Sms\Request\SendOtpRequest;
use LiveUX\NetgsmBundle\Sms\Request\SendSmsRequest;
use LiveUX\NetgsmBundle\Sms\Request\SmsMessageItem;

$messageBus->dispatch(new SendSmsMessage(
    request: new SendSmsRequest([
        new SmsMessageItem('05321234567', 'Siparişiniz hazırlandı!'),
    ]),
    account: 'default',
));

$messageBus->dispatch(new SendOtpMessage(
    request: new SendOtpRequest('05321234567', 'Dogrulama kodunuz: 482910'),
    account: 'default',
    expiresAt: new DateTimeImmutable('+3 minutes'),
));
```

## Symfony Web Profiler DataCollector & LiveUX Hub

Enabled automatically when `WebProfilerBundle` is registered in the active kernel and `kernel.debug = true`, and disabled automatically with zero recorder instantiation in production (`APP_ENV=prod`). Explicitly setting `liveux_netgsm.profiler.enabled: true` also works with `FrameworkBundle`'s built-in profiler in `WebTestCase`.

When one or more LiveUX bundles are installed, `LiveUXHubDataCollector` (`LiveUXProfilerHubPass`) automatically aggregates every `liveux.profiler_panel`-tagged collector under a single unified **LiveUX** Debug Toolbar entry and Profiler sidebar menu.

Inspects every Netgsm API call across all 7 services inside the Symfony Debug Toolbar & Profiler panel:
- Live vs. Sandbox badge per account
- API family (`auth`, `sms`, `iys`, `whatsapp`, `voice`, `fax`, `landline`), HTTP method, endpoint, status code, and latency in ms
- Returned `jobId`, error `requestId`, and `RateLimit-*` headers
- Automatic redaction of `Authorization`, `access_token`, `refresh_token`, `password`, `pin`, webhook headers/query secrets, SMS OTP bodies, and WhatsApp authentication template parameters (including Symfony `VarDumper` object casters via `VarDumperRedactor`)

## CLI Console Commands (All 9 Commands)

| Command | Purpose |
| :--- | :--- |
| `php bin/console liveux:netgsm:doctor [--account=...] [--offline]` | Verifies config, auth token acquisition, senders, and balance reachability |
| `php bin/console liveux:netgsm:balance [--account=...] [--stip=1\|2\|3] [--service=sms]` | Displays remaining packages, campaigns, and TRY credit |
| `php bin/console liveux:netgsm:senders [--account=...] [--set-default=HEADER]` | Lists approved sender headers and updates default sender |
| `php bin/console liveux:netgsm:send <recipient> [message] [--otp] [--enterprise] [--measure-only] [--numeric-sender] [--sender=...] [--encoding=...] [--iys=...]` | Sends a test SMS/OTP or measures exact SMS part length |
| `php bin/console liveux:netgsm:report [--job-id=...] [--start=...] [--stop=...] [--stats] [--month=YYYY-MM]` | Queries delivery reports (`GET /report`) or aggregated job stats (`GET /stats`) |
| `php bin/console liveux:netgsm:templates [--private-only] [--type=...] [--search=...] [--content=...]` | Lists available SMS templates and placeholder schemas |
| `php bin/console liveux:netgsm:blacklist [--check=...] [--add=...] [--remove=...]` | Lists, checks, adds, or removes blacklisted numbers |
| `php bin/console liveux:netgsm:webhooks <report\|inbox> <register\|delete> [--url=...] [--header=...]` | Registers or deletes account webhooks |
| `php bin/console liveux:netgsm:iys-search <recipient> [--brand-code=...] [--recipient-type=BIREYSEL\|TACIR] [--type=MESAJ\|ARAMA\|EPOSTA] [--path=SANTRAL\|SMSAPI\|WEBPORTAL]` | Queries Turkish IYS commercial consent status (`GET /iys/v1/consents`) |

> All 9 commands accept `-a` / `--account=<name>` to target a specific configured Netgsm account profile.
