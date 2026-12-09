<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\VoiceMessage;

use DateTimeImmutable;
use DateTimeZone;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\Event\VoiceMessageWebhookEvent;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\TransportException as NetgsmTransportException;
use LiveUX\NetgsmBundle\Http\InMemoryRequestRecorder;
use LiveUX\NetgsmBundle\Http\LegacyHttpClient;
use LiveUX\NetgsmBundle\Util\XmlEscaper;
use LiveUX\NetgsmBundle\VoiceMessage\Enum\VoiceCallStatus;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartDynamicVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceKeyAction;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceReportQuery;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceScenarioStep;
use LiveUX\NetgsmBundle\VoiceMessage\VoiceMessageClient;
use LiveUX\NetgsmBundle\Webhook\Controller\WebhookController;
use LiveUX\NetgsmBundle\Webhook\Payload\VoiceMessageWebhookPayload;
use LiveUX\NetgsmBundle\Webhook\WebhookHeaderVerifier;
use LiveUX\NetgsmBundle\Webhook\WebhookPayloadParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\Exception\TransportException as SymfonyTransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

final class VoiceMessageClientTest extends TestCase
{
    public function testSimpleDynamicCancelAudioAndReportsAndWebhook(): void
    {
        $capturedBodies = [];
        $mockHttp = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedBodies): MockResponse {
            $path = (string) parse_url($url, \PHP_URL_PATH);
            $capturedBodies[$path][] = (string) ($options['body'] ?? $url);

            return match ($path) {
                '/voicesms/send' => new MockResponse('00 987654'),
                '/voicesms/edit' => new MockResponse(json_encode(['code' => 200, 'message' => 'bulkid iptal islemine alindi.', 'bulkid' => '987654'], JSON_THROW_ON_ERROR)),
                '/voicesms/upload' => new MockResponse('153533506'),
                '/voicesms/uploadlist' => new MockResponse("153533506 | 8500000000 | 16.04.2026 15:55 | 10 | https://cdn/audio.wav\n"),
                '/voicesms/report' => new MockResponse("987654\t05321234567\t1\t2<br>987655\t60<br>"),
                default => new MockResponse(''),
            };
        });

        $account = new AccountConfig(name: 'voice', username: '8500000000', password: 'secret');
        $client = new VoiceMessageClient($account, new LegacyHttpClient($mockHttp));

        // Verify UTC timestamp converts to Europe/Istanbul (+3h -> 1300)
        $simple = $client->startSimple(new StartVoiceMessageRequest(
            numbers: ['5321234567'],
            text: 'Onay için 1 tuşlayınız.',
            keys: [new VoiceKeyAction('1', text: 'Onayınız alındı.')],
            startAt: new DateTimeImmutable('2026-04-16 10:00:00', new DateTimeZone('UTC')),
            ringTime: 20,
        ));
        self::assertSame('00', $simple->code);
        self::assertSame('987654', $simple->bulkId);
        self::assertStringContainsString('<starttime>1300</starttime>', $capturedBodies['/voicesms/send'][0]);
        self::assertStringContainsString('<text>Onay için 1 tuşlayınız.</text>', $capturedBodies['/voicesms/send'][0]);
        self::assertStringNotContainsString('<audioid>', $capturedBodies['/voicesms/send'][0]);

        $dynamic = $client->startDynamic(new StartDynamicVoiceMessageRequest(
            steps: [
                new VoiceScenarioStep(1, text: 'Merhaba'),
                new VoiceScenarioStep(2, audioId: '153533506'),
            ],
            numbers: ['5321234567'],
        ));
        self::assertSame('987654', $dynamic->bulkId);
        self::assertStringContainsString('<series s="1"><text>Merhaba</text></series>', $capturedBodies['/voicesms/send'][1]);
        self::assertStringContainsString('<series s="2"><audioid>153533506</audioid></series>', $capturedBodies['/voicesms/send'][1]);

        $cancelled = $client->cancel('987654');
        self::assertSame(200, $cancelled->code);

        $tmpWav = sys_get_temp_dir() . '/liveux_test_audio.wav';
        file_put_contents($tmpWav, 'RIFFTEST');
        try {
            $uploaded = $client->uploadAudio($tmpWav);
            self::assertSame('153533506', $uploaded->audioId);
        } finally {
            @unlink($tmpWav);
        }

        $audios = $client->listAudioFiles(new DateTimeImmutable('2026-04-15 12:00:00'), new DateTimeImmutable('2026-04-16 12:00:00'));
        self::assertCount(1, $audios);
        self::assertSame(10, $audios[0]->durationSeconds);

        // Verify non-0-indexed bulkIds work safely
        $reports = $client->getReports(new VoiceReportQuery([2 => '987654', 5 => '987655']));
        self::assertCount(2, $reports);
        self::assertSame(VoiceCallStatus::ANSWERED, $reports[0]->status);
        self::assertSame('2', $reports[0]->keyPressed);
        self::assertTrue($reports[1]->notFound);

        // Webhook with secret header
        $dispatcher = new EventDispatcher();
        $captured = null;
        $dispatcher->addListener(VoiceMessageWebhookEvent::class, static function (VoiceMessageWebhookEvent $e) use (&$captured): void {
            $captured = $e;
        });

        $controller = new WebhookController(
            new NetgsmConfig('default', [], webhooksEnabled: true, voiceWebhookHeader: 'X-Voice-Secret: voice-ok'),
            new WebhookHeaderVerifier(),
            new WebhookPayloadParser(),
            $dispatcher,
        );

        $resp = $controller->voice(Request::create('/webhooks/netgsm/voice', 'POST', [], [], [], [
            'HTTP_X_VOICE_SECRET' => 'voice-ok',
        ], json_encode([
            'bulkid' => 987654,
            'caller' => '8500000000',
            'callee' => '5321234567',
            'state' => 1,
            'type' => 3,
            'bilsec' => 14,
            'detail' => ['push_button' => 1, 'survey_taskid' => 2],
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(200, $resp->getStatusCode());
        self::assertInstanceOf(VoiceMessageWebhookEvent::class, $captured);
        self::assertSame(VoiceCallStatus::ANSWERED, $captured->payload->state);
        self::assertSame('1', $captured->payload->pushButton);

        // Voice webhook preserves '*' and '#' DTMF keys and normalizes '-' to null
        $starPayload = VoiceMessageWebhookPayload::fromArray(['bulkid' => '987654', 'state' => 1, 'detail' => ['push_button' => '*']]);
        $hashPayload = VoiceMessageWebhookPayload::fromArray(['bulkid' => '987654', 'state' => 1, 'detail' => ['push_button' => '#']]);
        $dashPayload = VoiceMessageWebhookPayload::fromArray(['bulkid' => '987654', 'state' => 1, 'detail' => ['push_button' => '-']]);
        self::assertSame('*', $starPayload->pushButton);
        self::assertSame('#', $hashPayload->pushButton);
        self::assertNull($dashPayload->pushButton);

        // Netgsm type=0 single-bulkId report rows omitting bulkid (3-col & 2-col), >PHP_INT_MAX audioId, and keyPressed=-1/10
        $type0Http = new MockHttpClient([
            new MockResponse("05321234567\t1\t2\n05321234568\t1\t-\n05321234569\t1\t#\n05321234570\t1\n"),
            new MockResponse('12345678901234567890123456'),
        ]);
        $type0Client = new VoiceMessageClient($account, new LegacyHttpClient($type0Http));
        $abandonedQuery = new VoiceReportQuery(['777888'], keyPressed: VoiceReportQuery::KEY_ABANDONED);
        self::assertSame(-1, $abandonedQuery->keyPressed);
        self::assertSame(10, (new VoiceReportQuery(['777888'], keyPressed: VoiceReportQuery::KEY_NONE))->keyPressed);

        $type0Reports = $type0Client->getReports($abandonedQuery);
        self::assertCount(4, $type0Reports);
        self::assertSame('777888', $type0Reports[0]->bulkId);
        self::assertSame('05321234567', $type0Reports[0]->number);
        self::assertSame(VoiceCallStatus::ANSWERED, $type0Reports[0]->status);
        self::assertSame('2', $type0Reports[0]->keyPressed);
        self::assertNull($type0Reports[1]->keyPressed);
        self::assertSame('#', $type0Reports[2]->keyPressed);
        self::assertSame('05321234570', $type0Reports[3]->number);
        self::assertNull($type0Reports[3]->keyPressed);

        $tmpHugeWav = sys_get_temp_dir() . '/liveux_huge_id.wav';
        file_put_contents($tmpHugeWav, 'RIFF');
        try {
            self::assertSame('12345678901234567890123456', $type0Client->uploadAudio($tmpHugeWav)->audioId);
        } finally {
            @unlink($tmpHugeWav);
        }
    }

    public function testRejectsHttp502RedactsQueryPasswordAndEnforcesXorValidation(): void
    {
        $account = new AccountConfig(name: 'voice', username: '8500000000', password: 'SuperSecretPassword');

        // Non-2xx HTTP 502 must throw ApiException and scrub HTML-encoded/XML/JSON secrets
        $http502 = new MockHttpClient(new MockResponse('<html>502 Bad Gateway ?usercode=850&amp;password=SuperSecretPassword <password>SuperSecretPassword</password></html>', ['http_code' => 502]));
        $client502 = new VoiceMessageClient($account, new LegacyHttpClient($http502));

        try {
            $client502->cancel('987654');
            self::fail('Expected ApiException on HTTP 502');
        } catch (ApiException $e) {
            self::assertSame(502, $e->httpStatus);
            self::assertStringNotContainsString('SuperSecretPassword', $e->getMessage());
        }

        // Transport error with password in URL must redact password from exception & profiler
        $recorder = new InMemoryRequestRecorder(enabled: true);
        $failingHttp = new MockHttpClient(static function (string $method, string $url): MockResponse {
            throw new SymfonyTransportException('Idle timeout reached for "' . $url . '".');
        });
        $clientErr = new VoiceMessageClient($account, new LegacyHttpClient($failingHttp, $recorder));

        try {
            $clientErr->cancel('987654');
            self::fail('Expected TransportException');
        } catch (NetgsmTransportException $e) {
            self::assertStringNotContainsString('SuperSecretPassword', $e->getMessage());
            self::assertStringContainsString('password=[REDACTED]', $e->getMessage());
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('SuperSecretPassword', (string) $recorder->getRecords()[0]->errorMessage);
        }

        // Unparseable report body (including 3-word error text & "Error 60") must throw ApiException instead of returning bogus entries
        foreach (['UNEXPECTED_GATEWAY_BODY', 'Service temporarily unavailable', 'Error 60'] as $garbageBody) {
            $httpGarbage = new MockHttpClient(new MockResponse($garbageBody));
            $clientGarbage = new VoiceMessageClient($account, new LegacyHttpClient($httpGarbage));
            $caughtGarbage = false;
            try {
                $clientGarbage->getReports(new VoiceReportQuery(['987654']));
            } catch (ApiException) {
                $caughtGarbage = true;
            }
            self::assertTrue($caughtGarbage, 'Expected ApiException for: ' . $garbageBody);
        }

        // uploadAudio rejects non-wav extension & legacy error codes ('70', '00') instead of returning fake audioId
        $tmpTxt = sys_get_temp_dir() . '/liveux_bad_audio.txt';
        file_put_contents($tmpTxt, 'NOTWAV');
        $tmpWav = sys_get_temp_dir() . '/liveux_code70.wav';
        file_put_contents($tmpWav, 'RIFF');
        try {
            $caughtExt = false;
            try {
                $client502->uploadAudio($tmpTxt);
            } catch (ConfigurationException) {
                $caughtExt = true;
            }
            self::assertTrue($caughtExt);

            $clientCode70 = new VoiceMessageClient($account, new LegacyHttpClient(new MockHttpClient([new MockResponse('70'), new MockResponse('00')])));
            $caught70 = false;
            try {
                $clientCode70->uploadAudio($tmpWav);
            } catch (ApiException) {
                $caught70 = true;
            }
            self::assertTrue($caught70);

            $caught00 = false;
            try {
                $clientCode70->uploadAudio($tmpWav);
            } catch (ApiException) {
                $caught00 = true;
            }
            self::assertTrue($caught00);
        } finally {
            @unlink($tmpTxt);
            @unlink($tmpWav);
        }

        // Voice DTO validations: webhookUrl, ringTime, DTMF keyInfo, comma in bulkId
        foreach ([
            static fn (): StartVoiceMessageRequest => new StartVoiceMessageRequest(['5321234567'], text: 'Hi', webhookUrl: 'ftp://bad'),
            static fn (): StartVoiceMessageRequest => new StartVoiceMessageRequest(['5321234567'], text: 'Hi', ringTime: 99),
            static fn (): VoiceKeyAction => new VoiceKeyAction('invalid', text: 'Hi'),
            static fn (): VoiceReportQuery => new VoiceReportQuery(['123,456']),
        ] as $invalidDto) {
            $caught = false;
            try {
                $invalidDto();
            } catch (ConfigurationException) {
                $caught = true;
            }
            self::assertTrue($caught);
        }

        // VoiceReportQuery rejects combining bulkIds with startAt/stopAt
        $caughtConflict = false;
        try {
            new VoiceReportQuery(['987654'], new DateTimeImmutable('-1 hour'), new DateTimeImmutable('now'));
        } catch (ConfigurationException) {
            $caughtConflict = true;
        }
        self::assertTrue($caughtConflict);

        // Unexpected cancel JSON without numeric code must throw ApiException instead of returning fake 200
        $httpBadCancel = new MockHttpClient(new MockResponse(json_encode(['error' => 'failed'], JSON_THROW_ON_ERROR)));
        $clientBadCancel = new VoiceMessageClient($account, new LegacyHttpClient($httpBadCancel));

        $caughtBadCancel = false;
        try {
            $clientBadCancel->cancel('987654');
        } catch (ApiException $e) {
            $caughtBadCancel = str_contains($e->getMessage(), 'failed');
        }
        self::assertTrue($caughtBadCancel);

        // HTTP 200 unexpected body echoing password must be scrubbed & truncated before throwing ApiException
        $http200Leak = new MockHttpClient(new MockResponse('<error><password>SuperSecretPassword</password>' . str_repeat('X', 400) . '</error>'));
        $client200Leak = new VoiceMessageClient($account, new LegacyHttpClient($http200Leak));
        try {
            $client200Leak->startSimple(new StartVoiceMessageRequest(['5321234567'], text: 'Hi'));
            self::fail('Expected ApiException on HTTP 200 error body');
        } catch (ApiException $e) {
            self::assertStringNotContainsString('SuperSecretPassword', $e->getMessage());
            self::assertLessThan(350, strlen($e->getMessage()));
        }

        // XmlEscaper strips XML 1.0 forbidden noncharacters U+FFFE and U+FFFF so XML always parses cleanly
        $escapedXml = '<root>' . XmlEscaper::escape("\u{FFFE}Merhaba\u{FFFF}") . '</root>';
        $parsedXml = simplexml_load_string($escapedXml);
        self::assertNotFalse($parsedXml);
        self::assertSame('Merhaba', (string) $parsedXml);

        // Mutual exclusivity between text and audioId
        $this->expectException(ConfigurationException::class);
        new StartVoiceMessageRequest(numbers: ['5321234567'], text: 'Hello', audioId: '12345');
    }
}
