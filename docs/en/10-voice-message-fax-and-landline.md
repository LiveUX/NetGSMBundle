# 10. Voice Message, Fax & Landline APIs

All three legacy Netgsm telecom services (`https://api.netgsm.com.tr`) authenticate using the account's `username` and `password` and automatically emit sanitized telemetry into the Symfony Web Profiler.

## Voice Message API (`VoiceMessageClientInterface`)

Inject `LiveUX\NetgsmBundle\VoiceMessage\VoiceMessageClientInterface` or call `$netgsm->voiceMessage()`.

### Simple TTS / Audio Call with DTMF Key Actions (`POST /voicesms/send`)

```php
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceKeyAction;

$started = $voice->startSimple(new StartVoiceMessageRequest(
    numbers: ['5321234567'],
    text: 'Randevunuzu onaylamak için 1, iptal etmek için 2 tuşlayınız.',
    keys: [
        new VoiceKeyAction('1', text: 'Randevunuz onaylandı.'),
        new VoiceKeyAction('2', text: 'Randevunuz iptal edildi.'),
    ],
    ringTime: 25,
    webhookUrl: 'https://example.com/webhooks/netgsm/voice?token=myVoiceSecret123',
));

$bulkId = $started->bulkId;
```

### Dynamic Multi-Step Scenarios, Audio Upload, Cancel & Reports

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartDynamicVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceReportQuery;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceScenarioStep;

// Upload .wav audio (max 4 MB) & list uploads
$uploaded = $voice->uploadAudio('/path/to/intro.wav');
$files = $voice->listAudioFiles(new DateTimeImmutable('-1 day'), new DateTimeImmutable('now'));

// Chain TTS + uploaded audio clips in order
$dynamic = $voice->startDynamic(new StartDynamicVoiceMessageRequest(
    steps: [
        new VoiceScenarioStep(1, audioId: $uploaded->audioId),
        new VoiceScenarioStep(2, text: 'Ödeme tutarınız 250 TL.'),
    ],
    numbers: ['5321234567'],
));

// Cancel a scheduled call or query delivery/DTMF reports
$voice->cancel($dynamic->bulkId);
$reports = $voice->getReports(new VoiceReportQuery(bulkIds: [$started->bulkId]));
```

Mount `@NetgsmBundle/config/routes.php` with `prefix: /webhooks/netgsm` (see [5. Webhooks & Symfony Events](05-webhooks-and-events.md)), set `liveux_netgsm.webhooks.enabled: true`, and authenticate Netgsm's URL-only `<url>` callback securely using `liveux_netgsm.webhooks.voice_header: 'query:token=myVoiceSecret123'` (matching `?token=...` on `webhookUrl`, keeping `allow_unauthenticated: false`). Then listen to `LiveUX\NetgsmBundle\Event\VoiceMessageWebhookEvent` on `POST /webhooks/netgsm/voice` to receive real-time call outcomes, duration (`billableSeconds`), DTMF `pushButton` (`?string`, including `*` and `#`), and recording links. For report filtering, `VoiceReportQuery::$keyPressed` accepts `0`–`9` as well as `VoiceReportQuery::KEY_ABANDONED` (`-1`) and `VoiceReportQuery::KEY_NONE` (`10`).

---

## Fax API (`FaxClientInterface`)

Inject `LiveUX\NetgsmBundle\Fax\FaxClientInterface` or call `$netgsm->fax()`.

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Fax\Request\FaxReportQuery;

// One-step helper: uploads PDF/DOCX/XLSX/JPG/PNG (max 8 MB) with random refId and dispatches
$sent = $fax->uploadAndSend('/path/to/contract.pdf', ['3121112233', '2124445566']);

// Or run the two steps manually:
$upload = $fax->uploadFile('/path/to/contract.pdf', refId: 'contract-2026-01');
// $fax->send(new SendFaxRequest($upload->refId, ['3121112233']));

// Query incoming faxes & transmission reports
$incoming = $fax->getIncomingFaxes(new DateTimeImmutable('-7 days'), new DateTimeImmutable('now'));
$reports = $fax->getReports(new FaxReportQuery(bulkIds: [$sent->jobId]));
```

---

## Landline API (`LandlineClientInterface`)

Inject `LiveUX\NetgsmBundle\Landline\LandlineClientInterface` or call `$netgsm->landline()`.

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Landline\Enum\CallDirection;

// Call Detail Records (INCOMING, OUTGOING, MISSED, ALL)
$calls = $landline->getCallDetails(new DateTimeImmutable('today 08:00'), CallDirection::ALL);
foreach ($calls->entries as $call) {
    // $call->caller, $call->called, $call->dateRaw, $call->duration, $call->callStatus
}

// Voicemail recordings (max 24-hour window)
$voicemails = $landline->getVoicemailMessages(
    startAt: new DateTimeImmutable('-12 hours'),
    stopAt: new DateTimeImmutable('now'),
);
```
