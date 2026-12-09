# 10. Sesli Mesaj, Faks ve Sabit Telefon API'leri

Bu üç servis (`https://api.netgsm.com.tr`) hesap profilindeki `username` ve `password` bilgileriyle çalışır ve tüm istekler otomatik olarak Symfony Web Profiler telemetrisine kaydedilir.

## Sesli Mesaj API (`VoiceMessageClientInterface`)

`LiveUX\NetgsmBundle\VoiceMessage\VoiceMessageClientInterface` enjekte edebilir veya `$netgsm->voiceMessage()` kullanabilirsiniz.

### Basit TTS / Ses Kaydı ve DTMF Tuşlama (`POST /voicesms/send`)

```php
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceKeyAction;

$baslatilan = $voice->startSimple(new StartVoiceMessageRequest(
    numbers: ['5321234567'],
    text: 'Randevunuzu onaylamak için 1, iptal etmek için 2 tuşlayınız.',
    keys: [
        new VoiceKeyAction('1', text: 'Randevunuz onaylandı.'),
        new VoiceKeyAction('2', text: 'Randevunuz iptal edildi.'),
    ],
    ringTime: 25,
    webhookUrl: 'https://ornek.com/webhooks/netgsm/voice?token=sesliGizliAnahtar123',
));

$bulkId = $baslatilan->bulkId;
```

### Dinamik Senaryo, `.wav` Yükleme, İptal ve Raporlama

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartDynamicVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceReportQuery;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceScenarioStep;

// .wav ses dosyası yükleme (maks. 4 MB) ve listeleme
$yuklenen = $voice->uploadAudio('/yol/karsilama.wav');
$dosyalar = $voice->listAudioFiles(new DateTimeImmutable('-1 day'), new DateTimeImmutable('now'));

// Sıralı ses + TTS dinamik senaryosu
$dinamik = $voice->startDynamic(new StartDynamicVoiceMessageRequest(
    steps: [
        new VoiceScenarioStep(1, audioId: $yuklenen->audioId),
        new VoiceScenarioStep(2, text: 'Ödeme tutarınız 250 TL.'),
    ],
    numbers: ['5321234567'],
));

// Zamanlanmış sesli mesaj iptali ve rapor sorgulama
$voice->cancel($dinamik->bulkId);
$raporlar = $voice->getReports(new VoiceReportQuery(bulkIds: [$baslatilan->bulkId]));
```

`@NetgsmBundle/config/routes.php` rotalarını `prefix: /webhooks/netgsm` ile bağlayın (bkz. [5. Webhook'lar ve Symfony Olayları](05-webhooklar-ve-olaylar.md)), `liveux_netgsm.webhooks.enabled: true` yapın ve yalnızca URL kabul eden Netgsm `<url>` callback'ini `allow_unauthenticated: false` güvenliğini bozmadan `liveux_netgsm.webhooks.voice_header: 'query:token=sesliGizliAnahtar123'` ile doğrulayın (`webhookUrl` içindeki `?token=...` ile eşleşir). Ardından anlık çağrı sonucu, konuşma süresi (`billableSeconds`), tuşlanan karakter (`pushButton`: `?string`, `*` ve `#` dahil) ve ses kaydı bağlantısı için `POST /webhooks/netgsm/voice` ucunda `VoiceMessageWebhookEvent` olayını dinleyin. Rapor filtrelemede `VoiceReportQuery::$keyPressed` alanı `0`–`9` yanında `VoiceReportQuery::KEY_ABANDONED` (`-1`) ve `VoiceReportQuery::KEY_NONE` (`10`) değerlerini de destekler.

---

## Faks API (`FaxClientInterface`)

`LiveUX\NetgsmBundle\Fax\FaxClientInterface` enjekte edebilir veya `$netgsm->fax()` kullanabilirsiniz.

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Fax\Request\FaxReportQuery;

// Tek adımda: rastgele refId ile dosyayı yükler (PDF/DOCX/XLSX/JPG/PNG, maks. 8 MB) ve faksı gönderir
$gonderilen = $fax->uploadAndSend('/yol/sozlesme.pdf', ['3121112233', '2124445566']);

// Dilerseniz iki adımı ayrı da çalıştırabilirsiniz:
$upload = $fax->uploadFile('/yol/sozlesme.pdf', refId: 'sozlesme-2026-01');
// $fax->send(new SendFaxRequest($upload->refId, ['3121112233']));

// Gelen fakslar ve faks iletim raporları
$gelenler = $fax->getIncomingFaxes(new DateTimeImmutable('-7 days'), new DateTimeImmutable('now'));
$raporlar = $fax->getReports(new FaxReportQuery(bulkIds: [$gonderilen->jobId]));
```

---

## Sabit Telefon API (`LandlineClientInterface`)

`LiveUX\NetgsmBundle\Landline\LandlineClientInterface` enjekte edebilir veya `$netgsm->landline()` kullanabilirsiniz.

```php
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Landline\Enum\CallDirection;

// Görüşme detayları (INCOMING, OUTGOING, MISSED, ALL)
$aramalar = $landline->getCallDetails(new DateTimeImmutable('today 08:00'), CallDirection::ALL);
foreach ($aramalar->entries as $cagri) {
    // $cagri->caller, $cagri->called, $cagri->dateRaw, $cagri->duration, $cagri->callStatus
}

// Telesekreter mesajları (maks. 24 saatlik aralık)
$mesajlar = $landline->getVoicemailMessages(
    startAt: new DateTimeImmutable('-12 hours'),
    stopAt: new DateTimeImmutable('now'),
);
```
