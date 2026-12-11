<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\Security;

use Closure;
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Auth\AuthClientInterface;
use LiveUX\NetgsmBundle\Auth\Token;
use LiveUX\NetgsmBundle\Auth\TokenManager;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Bridge\Notifier\NetgsmOptions;
use LiveUX\NetgsmBundle\Bridge\Notifier\NetgsmTransportFactory;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\DataCollector\LiveUXHubDataCollector;
use LiveUX\NetgsmBundle\DataCollector\NetgsmDataCollector;
use LiveUX\NetgsmBundle\Enum\FailReason;
use LiveUX\NetgsmBundle\Event\InboundSmsWebhookEvent;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Exception\ValidationException;
use LiveUX\NetgsmBundle\Exception\WebhookAuthenticationException;
use LiveUX\NetgsmBundle\Fax\Request\SendFaxRequest;
use LiveUX\NetgsmBundle\Http\InMemoryRequestRecorder;
use LiveUX\NetgsmBundle\Http\IysHttpClient;
use LiveUX\NetgsmBundle\Http\LegacyHttpClientInterface;
use LiveUX\NetgsmBundle\Http\MultipartBodyBuilder;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClient;
use LiveUX\NetgsmBundle\Http\RecordedRequest;
use LiveUX\NetgsmBundle\Http\WhatsAppHttpClient;
use LiveUX\NetgsmBundle\Iys\Request\SaveIysWebhookRequest;
use LiveUX\NetgsmBundle\Landline\LandlineClient;
use LiveUX\NetgsmBundle\NetgsmBundle;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Sms\Request\SendOtpRequest;
use LiveUX\NetgsmBundle\Sms\Request\TemplateMessageItem;
use LiveUX\NetgsmBundle\Sms\Request\WebhookRegistrationRequest;
use LiveUX\NetgsmBundle\Sms\Response\WebhookResponse;
use LiveUX\NetgsmBundle\Util\UploadFileValidator;
use LiveUX\NetgsmBundle\Util\UrlValidator;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartDynamicVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceScenarioStep;
use LiveUX\NetgsmBundle\VoiceMessage\VoiceMessageClient;
use LiveUX\NetgsmBundle\Webhook\Controller\WebhookController;
use LiveUX\NetgsmBundle\Webhook\WebhookHeaderVerifier;
use LiveUX\NetgsmBundle\Webhook\WebhookPayloadParser;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMediaType;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppMediaRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\UpdateWhatsAppProfileRequest;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppMessageListResponse;
use LiveUX\NetgsmBundle\WhatsApp\Response\WhatsAppTemplateCreateResponse;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Notifier\Exception\IncompleteDsnException;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\Service\ResetInterface;

final class SecurityAndPerformanceHardeningTest extends TestCase
{
    public function testUrlValidatorEnforcesHttpsOnBaseUrlsAndBlocksSsrfTargetsOnCallbackUrls(): void
    {
        // Loopback HTTP is permitted for local mock servers, non-loopback HTTP is rejected
        self::assertSame('http://127.0.0.1:8080/sms/v3', UrlValidator::assertBaseUrl('http://127.0.0.1:8080/sms/v3/', 'sms_base_url'));
        self::assertSame('https://ext-api.netgsm.com.tr/sms/v3', UrlValidator::assertBaseUrl('https://ext-api.netgsm.com.tr/sms/v3/', 'sms_base_url'));

        foreach ([
            'http://ext-api.netgsm.com.tr/sms/v3',
            'https://user:pass@ext-api.netgsm.com.tr/sms/v3',
            'https://ext-api.netgsm.com.tr/sms/v3?token=1',
            'https://ext-api.netgsm.com.tr/sms/v3#frag',
            'https://169.254.169.254/latest/meta-data',
            'https://2852039166/latest/meta-data',
            'https://100.100.100.200/latest/meta-data',
            'https://0.0.0.0/sms/v3',
            'https://[::]/sms/v3',
            'https://[fd00:ec2::254]/latest',
            'https://metadata.google.internal/computeMetadata/v1',
        ] as $unsafeBaseUrl) {
            $caught = false;
            try {
                new AccountConfig(name: 'bad', apiKey: '11111111-1111-1111-1111-111111111111', smsBaseUrl: $unsafeBaseUrl);
            } catch (ConfigurationException) {
                $caught = true;
            }
            self::assertTrue($caught, 'Expected ConfigurationException for base URL: ' . $unsafeBaseUrl);
        }

        // Public callback/media URLs block localhost, private RFC1918, CGNAT, link-local, and IMDS
        foreach ([
            'http://localhost/webhook',
            'https://127.0.0.1/webhook',
            'https://10.0.0.5/webhook',
            'https://172.16.5.4/webhook',
            'https://192.168.1.10/webhook',
            'https://169.254.169.254/webhook',
            'https://100.64.0.1/webhook',
            'https://2130706433/webhook',
            'https://2852039166/webhook',
            'https://0177.0.0.1/webhook',
            'https://127.1/webhook',
            'https://0x7f000001/webhook',
            'https://0.0.0.0/webhook',
            'https://[::]/webhook',
            'https://[::1]/webhook',
            'https://[::ffff:127.0.0.1]/webhook',
            'https://[::ffff:169.254.169.254]/webhook',
            'https://[fe80::1]/webhook',
            'https://user:secret@example.com/webhook',
        ] as $ssrfCallback) {
            $caught = false;
            try {
                new WebhookRegistrationRequest($ssrfCallback);
            } catch (ConfigurationException) {
                $caught = true;
            }
            self::assertTrue($caught, 'Expected SSRF block for callback URL: ' . $ssrfCallback);
        }

        // Error messages must scrub query secrets AND fragment secrets (even without ?query)
        try {
            new SaveIysWebhookRequest('https://127.0.0.1/iys?token=superSecretQueryToken999');
            self::fail('Expected ConfigurationException for loopback IYS webhookUrl.');
        } catch (ConfigurationException $e) {
            self::assertStringNotContainsString('superSecretQueryToken999', $e->getMessage());
        }

        try {
            new WebhookRegistrationRequest('https://example.com/hook#fragmentSecretToken777');
            self::fail('Expected ConfigurationException for fragment in WebhookRegistrationRequest.');
        } catch (ConfigurationException $e) {
            self::assertStringNotContainsString('fragmentSecretToken777', $e->getMessage());
        }

        // Media & profile links allow fragments while still enforcing public hosts
        $mediaReq = new SendWhatsAppMediaRequest('905321234567', WhatsAppMediaType::DOCUMENT, link: 'https://cdn.example.com/doc.pdf#page=2');
        self::assertSame('https://cdn.example.com/doc.pdf#page=2', $mediaReq->link);

        $profileReq = new UpdateWhatsAppProfileRequest(websites: ['https://example.com/about#team']);
        self::assertSame(['https://example.com/about#team'], $profileReq->websites);

        // Notifier DSN rejects malformed custom host
        $factory = new NetgsmTransportFactory();
        $this->expectException(IncompleteDsnException::class);
        $factory->create(new Dsn('netgsm://api-key@bad..host'));
    }

    public function testUploadValidatorBlocksStreamWrappersUncAndExtensionSpoofingAndStreamsLargeFiles(): void
    {
        foreach ([
            'php://filter/read=convert.base64-encode/resource=index.php',
            'phar://archive.phar/payload.wav',
            'ftp://attacker.example.com/audio.wav',
            'data:audio/wav;base64,AAAA',
            'compress.zlib://file.wav',
            '\\\\fileserver\\share\\secret.wav',
            '//fileserver/share/secret.wav',
            "voice\0.wav",
        ] as $forbiddenPath) {
            $caught = false;
            try {
                UploadFileValidator::validateAndResolve($forbiddenPath, null, ['wav'], 4_194_304, 'TestUpload');
            } catch (ConfigurationException) {
                $caught = true;
            }
            self::assertTrue($caught, 'Expected UploadFileValidator to reject: ' . $forbiddenPath);
        }

        // Source-extension spoofing (.env disguised via $filename = 'report.pdf') must be rejected
        $spoofPath = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'netgsm_test_' . bin2hex(random_bytes(6)) . '.env';
        file_put_contents($spoofPath, 'APP_SECRET=top-secret');
        try {
            $caughtSpoof = false;
            try {
                UploadFileValidator::validateAndResolve($spoofPath, 'report.pdf', ['pdf'], 1_048_576, 'FaxUpload');
            } catch (ConfigurationException) {
                $caughtSpoof = true;
            }
            self::assertTrue($caughtSpoof);
        } finally {
            @unlink($spoofPath);
        }

        // Small file (<= 1 MB): validateAndResolve reads atomically from fd and buildStreamable returns string
        $smallPath = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'netgsm_small_' . bin2hex(random_bytes(6)) . '.pdf';
        file_put_contents($smallPath, '%PDF-1.4 small');
        try {
            $smallSpec = UploadFileValidator::validateAndResolve($smallPath, null, ['pdf'], 8_388_608, 'FaxUpload');
            self::assertArrayHasKey('content', $smallSpec);
            $smallMultipart = MultipartBodyBuilder::buildStreamable(['refid' => '123'], ['dosya' => $smallSpec]);
            self::assertIsString($smallMultipart['body']);
            self::assertStringContainsString('%PDF-1.4 small', $smallMultipart['body']);
        } finally {
            @unlink($smallPath);
        }

        // Large file (> 1 MB): validateAndResolve defers reading and buildStreamable returns 64 KB chunked Closure
        $largePath = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'netgsm_large_' . bin2hex(random_bytes(6)) . '.mp4';
        $largePayload = str_repeat('ABCD1234', 140_000); // 1,120,000 bytes (> 1 MB)
        file_put_contents($largePath, $largePayload);
        try {
            $largeSpec = UploadFileValidator::validateAndResolve($largePath, 'clip.mp4', ['mp4'], 5_242_880, 'WhatsAppVideo');
            self::assertArrayNotHasKey('content', $largeSpec);

            $streamMultipart = MultipartBodyBuilder::buildStreamable(['to' => '905321234567', 'type' => 'file'], ['file' => $largeSpec]);
            self::assertInstanceOf(Closure::class, $streamMultipart['body']);

            $assembled = '';
            $chunkCount = 0;
            $stream = $streamMultipart['body'];
            while (($chunk = $stream(65_536)) !== '') {
                $assembled .= $chunk;
                ++$chunkCount;
            }

            self::assertGreaterThan(15, $chunkCount);
            self::assertStringContainsString('filename="clip.mp4"', $assembled);
            self::assertStringContainsString('Content-Type: video/mp4', $assembled);
            self::assertStringContainsString($largePayload, $assembled);

            // Mid-stream abort while an external reference retains $options['body'] (like TraceableHttpClient)
            // must still deterministically close the file handle in finally so unlink() succeeds on Windows!
            $retainedBodyClosure = null;
            $abortingHttp = new MockHttpClient(static function (string $method, string $url, array $options) use (&$retainedBodyClosure): MockResponse {
                $bodyClosure = $options['body'] ?? null;
                TestCase::assertInstanceOf(Closure::class, $bodyClosure);
                $retainedBodyClosure = $bodyClosure;
                // Read past field & file headers into the open file handle, then abort before EOF!
                $bodyClosure(65_536);
                $bodyClosure(65_536);

                return new MockResponse('{"status":false,"message":"Aborted early"}', ['http_code' => 500]);
            });
            $waHttp = new WhatsAppHttpClient($abortingHttp);
            $waAccount = new AccountConfig(name: 'wa', username: '8500000000', password: 'secretPassword');
            $caughtAbort = false;
            try {
                $waHttp->requestMultipart($waAccount, '/messages/video', ['to' => '905321234567', 'type' => 'file'], ['file' => $largeSpec]);
            } catch (ApiException) {
                $caughtAbort = true;
            }
            self::assertTrue($caughtAbort);
            self::assertInstanceOf(Closure::class, $retainedBodyClosure);
            self::assertSame('', $retainedBodyClosure(65_536));
            self::assertTrue(unlink($largePath));
        } finally {
            if (is_file($largePath)) {
                @unlink($largePath);
            }
        }
    }

    public function testDebugInfoRedactionAndContainerDoesNotExposeRawConfigParameter(): void
    {
        $account = new AccountConfig(
            name: 'prod',
            apiKey: 'secret-api-key-uuid-12345',
            iysApiKey: 'secret-iys-key-uuid-67890',
            username: '8500000000',
            password: 'superSecretPassword!',
            accessToken: 'eyJhbGciOiJIUzI1NiJ9.secret.jwt',
        );
        $config = new NetgsmConfig(
            defaultAccount: 'prod',
            accounts: ['prod' => $account],
            webhooksEnabled: true,
            reportWebhookHeader: 'X-Secret: webhookTopSecretValue',
        );
        $token = new Token('access-jwt-secret-999', 'Bearer', 3600, new DateTimeImmutable('+1 hour'), 'refresh-secret-888', 'sms', 1, 1);
        $otpReq = new SendOtpRequest('5321234567', 'Kodunuz: 948271', 'BRAND');
        $hookReq = new WebhookRegistrationRequest('https://example.com/hook?token=urlQuerySecret111', '  X-Hook :   headerSecret222  ');
        $hookRes = new WebhookResponse('https://example.com/hook?token=urlQuerySecret111', 'X-Hook: headerSecret222', null);
        $iysHookReq = new SaveIysWebhookRequest('https://example.com/iys?key=iysUrlSecret333', 123456);
        $voiceReq = new StartVoiceMessageRequest(['5321234567'], text: 'Merhaba', webhookUrl: 'https://example.com/voice?token=voiceUrlSecret444');
        $dynVoiceReq = new StartDynamicVoiceMessageRequest([new VoiceScenarioStep(1, text: 'Merhaba')], ['5321234567'], webhookUrl: 'https://example.com/voice?token=dynUrlSecret555');

        self::assertSame('X-Hook: headerSecret222', $hookReq->headers);

        $dump = print_r([$account, $config, $token, $otpReq, $hookReq, $hookRes, $iysHookReq, $voiceReq, $dynVoiceReq], true);
        foreach ([
            'secret-api-key-uuid-12345',
            'secret-iys-key-uuid-67890',
            'superSecretPassword!',
            'eyJhbGciOiJIUzI1NiJ9.secret.jwt',
            'webhookTopSecretValue',
            'access-jwt-secret-999',
            'refresh-secret-888',
            '948271',
            'urlQuerySecret111',
            'headerSecret222',
            'iysUrlSecret333',
            'voiceUrlSecret444',
            'dynUrlSecret555',
        ] as $secret) {
            self::assertStringNotContainsString($secret, $dump);
        }

        // Verify NetgsmBundle::loadExtension does NOT leak liveux_netgsm.raw_config in ContainerBuilder parameters
        // and clears kernel.reset on InMemoryRequestRecorder when profiler is disabled.
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.debug', false);
        $builder->setParameter('kernel.bundles', []);
        $bundle = new NetgsmBundle();
        $instanceof = [];
        $phpLoader = new PhpFileLoader($builder, new FileLocator(\dirname(__DIR__, 3) . '/src'));
        $configurator = new ContainerConfigurator($builder, $phpLoader, $instanceof, \dirname(__DIR__, 3) . '/src', 'NetgsmBundle.php');

        $bundle->loadExtension([
            'default_account' => 'default',
            'http_client' => null,
            'cache_pool' => null,
            'lock_factory' => null,
            'profiler' => ['enabled' => false],
            'webhooks' => [
                'enabled' => false,
                'allow_unauthenticated' => false,
                'trusted_ips' => ['203.0.113.0/24'],
                'max_payload_bytes' => 65536,
                'report_header' => 'X-Secret: containerSecretValue',
                'inbox_header' => null,
                'whatsapp_header' => null,
                'voice_header' => null,
                'iys_header' => null,
            ],
            'accounts' => [
                'default' => [
                    'sandbox' => true,
                    'username' => '8500000000',
                    'password' => 'containerPasswordSecret',
                ],
            ],
        ], $configurator, $builder);

        self::assertFalse($builder->getParameterBag()->has('liveux_netgsm.raw_config'));
        self::assertFalse($builder->getDefinition(InMemoryRequestRecorder::class)->hasTag('kernel.reset'));

        // Verify a real PhpDumper-generated container dumps lazy proxies implementing ResetInterface so services_resetter->reset() succeeds
        $builder->register('http_client', MockHttpClient::class);
        $builder->setAlias('test.netgsm.manager', NetgsmManagerInterface::class)->setPublic(true);
        $builder->setAlias('test.netgsm.tokens', TokenManagerInterface::class)->setPublic(true);
        $builder->compile();

        $dumpedClass = 'NetgsmDumpedLazyContainer_' . bin2hex(random_bytes(6));
        $dumpedFile = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . $dumpedClass . '.php';
        $dumper = new PhpDumper($builder);
        $dumpedCode = $dumper->dump(['class' => $dumpedClass]);
        self::assertIsString($dumpedCode);
        file_put_contents($dumpedFile, $dumpedCode);

        try {
            require_once $dumpedFile;
            /** @var ContainerInterface $dumpedContainer */
            $dumpedContainer = new $dumpedClass();
            $lazyManager = $dumpedContainer->get('test.netgsm.manager');
            $lazyTokens = $dumpedContainer->get('test.netgsm.tokens');
            self::assertInstanceOf(NetgsmManagerInterface::class, $lazyManager);
            self::assertInstanceOf(ResetInterface::class, $lazyManager);
            self::assertInstanceOf(TokenManagerInterface::class, $lazyTokens);
            self::assertInstanceOf(ResetInterface::class, $lazyTokens);
            self::assertSame('default', $lazyManager->getDefaultAccountName());

            $lazyManager->reset();
            $lazyTokens->reset();
        } finally {
            @unlink($dumpedFile);
        }
    }

    public function testWebhookControllerEnforcesMethodContentTypeIpAllowlistPayloadCapAndTripleSlashHppGuard(): void
    {
        $config = new NetgsmConfig(
            defaultAccount: 'default',
            accounts: [],
            webhooksEnabled: true,
            inboxWebhookHeader: 'X-Inbox-Secret: my-inbox-secret',
            webhookTrustedIps: ['203.0.113.0/24'],
            maxWebhookPayloadBytes: 1024,
        );

        $dispatcher = new EventDispatcher();
        $downstreamBody = null;
        $capturedCorrelationId = null;
        $dispatcher->addListener(InboundSmsWebhookEvent::class, static function (InboundSmsWebhookEvent $event) use (&$downstreamBody, &$capturedCorrelationId): void {
            $downstreamBody = $event->httpRequest->getContent();
            $capturedCorrelationId = $event->payload->correlationId;
        });

        $controller = new WebhookController($config, new WebhookHeaderVerifier(), new WebhookPayloadParser(), $dispatcher);

        // 1. Non-POST method -> 405 Method Not Allowed with Allow: POST
        $getResp = $controller->inbox(Request::create('/webhooks/netgsm/inbox', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.10']));
        self::assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $getResp->getStatusCode());
        self::assertSame('POST', $getResp->headers->get('Allow'));

        // 2. Untrusted source IP -> 403 Forbidden (checked before secret verification or body reading)
        $untrustedResp = $controller->inbox(Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.99',
            'HTTP_X_INBOX_SECRET' => 'my-inbox-secret',
        ], '{}'));
        self::assertSame(Response::HTTP_FORBIDDEN, $untrustedResp->getStatusCode());

        // 3. Browser form-POST CSRF Content-Types -> 415 Unsupported Media Type
        foreach (['text/plain', 'multipart/form-data; boundary=---123', 'text/html; charset=utf-8'] as $badMediaType) {
            $csrfResp = $controller->inbox(Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], [
                'REMOTE_ADDR' => '203.0.113.10',
                'CONTENT_TYPE' => $badMediaType,
                'HTTP_X_INBOX_SECRET' => 'my-inbox-secret',
            ], '{}'));
            self::assertSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $csrfResp->getStatusCode());
        }

        // 4. Oversized body (> 1024 bytes) -> 413 Payload Too Large
        $oversizedJson = json_encode([
            'messageId' => 'm-1',
            'messageDateTime' => '2026-10-01 12:00:00',
            'sourceNumber' => '5321234567',
            'content' => str_repeat('X', 1200),
            'subscriberNumber' => '8500000000',
        ], JSON_THROW_ON_ERROR);
        $tooLargeResp = $controller->inbox(Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.10',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_INBOX_SECRET' => 'my-inbox-secret',
        ], $oversizedJson));
        self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $tooLargeResp->getStatusCode());

        // 5. Valid trusted POST succeeds, preserves downstream Request::getContent(), and strips CTLs from X-Correlation-Id
        $validJson = json_encode([
            'messageId' => 'm-ok',
            'messageDateTime' => '2026-10-01 12:00:00',
            'sourceNumber' => '5321234567',
            'content' => 'TAMAM',
            'subscriberNumber' => '8500000000',
        ], JSON_THROW_ON_ERROR);
        $okResp = $controller->inbox(Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.42',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_INBOX_SECRET' => 'my-inbox-secret',
            'HTTP_X_CORRELATION_ID' => "corr-123\r\nINJECTED",
        ], $validJson));
        self::assertSame(Response::HTTP_OK, $okResp->getStatusCode());
        self::assertSame($validJson, $downstreamBody);
        self::assertSame('corr-123INJECTED', $capturedCorrelationId);

        // 6. Triple-slash REQUEST_URI ("///path?token=spoof&token=secret") must NOT bypass duplicate-param check when QUERY_STRING is absent
        $verifier = new WebhookHeaderVerifier();
        $tripleSlashReq = new Request(
            query: ['token' => 'real-secret'],
            server: ['REQUEST_URI' => '///webhooks/netgsm/voice?token=spoof&token=real-secret'],
        );
        $caughtTripleSlash = false;
        try {
            $verifier->verify($tripleSlashReq, 'query:token=real-secret');
        } catch (WebhookAuthenticationException) {
            $caughtTripleSlash = true;
        }
        self::assertTrue($caughtTripleSlash);

        // 7. FailReason status 21 -> REPORT_NOT_FORWARDED & numeric WhatsApp webhook ID support
        self::assertSame(FailReason::REPORT_NOT_FORWARDED, FailReason::fromWebhookStatusAndError(21, null));
        $parser = new WebhookPayloadParser();
        $waNumeric = $parser->parseWhatsApp('{"id":987654321,"status":"delivered"}');
        self::assertSame('987654321', $waNumeric->id);
    }

    public function testInMemoryRequestRecorderRingBufferPreservesChronologicalOrderAndTotals(): void
    {
        $recorder = new InMemoryRequestRecorder(enabled: true);
        $now = new DateTimeImmutable('2026-12-10T12:00:00+00:00');

        for ($i = 1; $i <= 155; ++$i) {
            $recorder->record(new RecordedRequest(
                account: 'default',
                sandbox: true,
                api: 'sms',
                method: 'POST',
                endpoint: '/send/' . $i,
                statusCode: $i % 10 === 0 ? 500 : 202,
                durationMs: 1.0,
                occurredAt: $now,
                successful: $i % 10 !== 0,
            ));
        }

        $records = $recorder->getRecords();
        self::assertCount(InMemoryRequestRecorder::MAX_RECORDS, $records);
        self::assertSame(155, $recorder->getTotalRequestCount());
        self::assertSame(15, $recorder->getTotalErrorCount());
        self::assertSame(55, $recorder->getDroppedCount());
        self::assertSame('/send/56', $records[0]->endpoint);
        self::assertSame('/send/155', $records[99]->endpoint);

        $recorder->reset();
        self::assertSame([], $recorder->getRecords());
        self::assertSame(0, $recorder->getTotalRequestCount());
        self::assertSame(0, $recorder->getDroppedCount());
    }

    public function testTransportClientsAndDtosHandleEdgeCasesAndBlockInjections(): void
    {
        $noopTokens = new class implements TokenManagerInterface {
            public function getAccessToken(AccountConfig $account, ?string $scope = null): string
            {
                return 'tok-123';
            }

            public function refreshAfterUnauthorized(AccountConfig $account, string $rejectedAccessToken, ?string $scope = null): string
            {
                return 'tok-456';
            }

            public function invalidate(AccountConfig $account, ?string $scope = null): void
            {
            }
        };

        $smsAccount = new AccountConfig(name: 'live', apiKey: '11111111-1111-1111-1111-111111111111');
        $smsHttp = new NetgsmHttpClient(new MockHttpClient([new MockResponse('{}')]), $noopTokens);

        // Path traversal, query injection, reserved headers, and CTL header values must throw ConfigurationException
        foreach (['../auth/v3/token', '/send?override=1', '/send#frag', "/send\r\n"] as $badPath) {
            $caught = false;
            try {
                $smsHttp->request($smsAccount, 'POST', $badPath);
            } catch (ConfigurationException) {
                $caught = true;
            }
            self::assertTrue($caught, 'Expected path validation failure for: ' . $badPath);
        }

        foreach ([
            ['Host' => 'evil.example.com'],
            ['Content-Type' => 'text/plain'],
            ['Bad Header' => 'val'],
            ['X-Custom' => "ok\r\nX-Injected: 1"],
        ] as $badHeaders) {
            $caught = false;
            try {
                $smsHttp->request($smsAccount, 'GET', '/senders', [], null, $badHeaders);
            } catch (ConfigurationException) {
                $caught = true;
            }
            self::assertTrue($caught);
        }

        // IYS bulk `data.erroritem` violations are extracted into ValidationException::$violations
        $iysHttp = new IysHttpClient(new MockHttpClient([
            new MockResponse(json_encode([
                'success' => false,
                'errorCode' => 70,
                'message' => 'Validation error',
                'data' => [
                    'erroritem' => [
                        ['index' => 2, 'field' => 'recipient', 'message' => 'Invalid phone format'],
                    ],
                ],
            ], JSON_THROW_ON_ERROR), ['http_code' => 422]),
        ]), $noopTokens);

        try {
            $iysHttp->request($smsAccount, 'POST', '/consents', [], ['brandCode' => 100]);
            self::fail('Expected ValidationException from IysHttpClient.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->violations);
            self::assertSame('items[2].recipient', $e->violations[0]->field);
            self::assertSame('Invalid phone format', $e->violations[0]->message);
        }

        // WhatsApp catches HTTP 200 `{data: {error: ...}}` envelope failures and sets rawErrorCode='401' on HTTP 401
        $waAccount = new AccountConfig(name: 'wa', username: '8500000000', password: 'secretPassword');
        $waHttp = new WhatsAppHttpClient(new MockHttpClient([
            new MockResponse('{"data":{"error":{"code":131009,"message":"Parameter value is not valid"}}}', ['http_code' => 200]),
            new MockResponse('{"message":"Unauthorized"}', ['http_code' => 401]),
        ]));

        try {
            $waHttp->requestJson($waAccount, 'POST', '/messages/text', ['to' => '905321234567']);
            self::fail('Expected ApiException on HTTP 200 data.error envelope.');
        } catch (ApiException $e) {
            self::assertSame('131009', $e->rawErrorCode);
            self::assertStringContainsString('Parameter value is not valid', $e->getMessage());
        }

        try {
            $waHttp->requestJson($waAccount, 'GET', '/template/list');
            self::fail('Expected AuthenticationException on HTTP 401.');
        } catch (AuthenticationException $e) {
            self::assertSame('401', $e->rawErrorCode);
        }

        // WhatsApp double-nested `data.data` unwrapping
        $tplRes = WhatsAppTemplateCreateResponse::fromArray(['status' => true, 'data' => ['data' => ['id' => 'tpl-77', 'status' => 'PENDING', 'category' => 'AUTHENTICATION']]]);
        self::assertSame('tpl-77', $tplRes->id);
        $listRes = WhatsAppMessageListResponse::fromArray(['status' => true, 'data' => ['data' => ['current_page' => 2, 'total_records' => 1, 'total_pages' => 2, 'rows' => [['id' => 'wamid.1']]]]]);
        self::assertSame(2, $listRes->currentPage);
        self::assertCount(1, $listRes->rows);

        // LandlineClient blocks UTF-16 BOM XML before regex DOCTYPE check
        $utf16Xml = "\xFE\xFF" . mb_convert_encoding('<?xml version="1.0"?><!DOCTYPE foo><main/>', 'UTF-16BE', 'UTF-8');
        $legacyStub = new class($utf16Xml) implements LegacyHttpClientInterface {
            public function __construct(private readonly string $payload)
            {
            }

            public function postXml(AccountConfig $account, string $api, string $path, string $xml): string
            {
                return $this->payload;
            }

            public function postJson(AccountConfig $account, string $api, string $path, array $payload): string
            {
                return $this->payload;
            }

            public function postQuery(AccountConfig $account, string $api, string $path, array $query): string
            {
                return $this->payload;
            }

            public function postMultipart(AccountConfig $account, string $api, string $path, array $fields, array $files = []): string
            {
                return $this->payload;
            }
        };
        $landline = new LandlineClient($waAccount, $legacyStub);
        $caughtUtf16 = false;
        try {
            $landline->getCallDetails();
        } catch (TransportException) {
            $caughtUtf16 = true;
        }
        self::assertTrue($caughtUtf16);

        // Dynamic Voice steps are sorted ascending by order and non-numeric bulkId on "00 error" throws ApiException
        $dynReq = new StartDynamicVoiceMessageRequest(
            steps: [new VoiceScenarioStep(3, text: 'Uc'), new VoiceScenarioStep(1, text: 'Bir'), new VoiceScenarioStep(2, text: 'Iki')],
            numbers: ['5321234567'],
        );
        self::assertSame([1, 2, 3], array_map(static fn (VoiceScenarioStep $s): int => $s->order, $dynReq->steps));

        $voiceBadStub = new class implements LegacyHttpClientInterface {
            public function postXml(AccountConfig $account, string $api, string $path, string $xml): string
            {
                return '00 invalid_non_numeric_token';
            }

            public function postJson(AccountConfig $account, string $api, string $path, array $payload): string
            {
                return '';
            }

            public function postQuery(AccountConfig $account, string $api, string $path, array $query): string
            {
                return '';
            }

            public function postMultipart(AccountConfig $account, string $api, string $path, array $fields, array $files = []): string
            {
                return '';
            }
        };
        $voiceClient = new VoiceMessageClient($waAccount, $voiceBadStub);
        $caughtBadVoiceId = false;
        try {
            $voiceClient->startDynamic($dynReq);
        } catch (ApiException) {
            $caughtBadVoiceId = true;
        }
        self::assertTrue($caughtBadVoiceId);

        // DTO edge-case guards (TemplateMessageItem non-finite float, NetgsmOptions stopAt < startAt, SendFaxRequest refId/recipient)
        foreach ([
            static fn () => new TemplateMessageItem(1, '5321234567', ['amount' => \INF]),
            static fn () => new NetgsmOptions(startAt: new DateTimeImmutable('2026-10-02T10:00:00Z'), stopAt: new DateTimeImmutable('2026-10-01T10:00:00Z')),
            static fn () => new SendFaxRequest("bad\r\nref", ['3121234567']),
            static fn () => new SendFaxRequest('ref-1', ['not-a-phone']),
        ] as $invalidDtoFactory) {
            $caught = false;
            try {
                $invalidDtoFactory();
            } catch (ConfigurationException) {
                $caught = true;
            }
            self::assertTrue($caught);
        }

        // LiveUXHubDataCollector allowlists metric status and NetgsmDataCollector distinguishes iys_api_key from api_key
        $hub = new LiveUXHubDataCollector();
        $fakeCollector = new class {
            /**
             * @return array<string, mixed>
             */
            public function getLiveuxProfilerSummary(): array
            {
                return [
                    'label' => 'Custom',
                    'status' => 'warning',
                    'metrics' => [
                        ['label' => 'Safe', 'value' => '1', 'status' => 'red'],
                        ['label' => 'Injected', 'value' => '2', 'status' => 'red" onclick="alert(1)'],
                    ],
                ];
            }
        };
        $summary = $hub->summarize($fakeCollector, 'Fallback');
        self::assertSame('red', $summary['metrics'][0]['status'] ?? null);
        self::assertArrayNotHasKey('status', $summary['metrics'][1]);

        $iysOnlyConfig = new NetgsmConfig('iys_only', [
            'iys_only' => new AccountConfig(name: 'iys_only', iysApiKey: '22222222-2222-2222-2222-222222222222', scope: 'iys'),
        ]);
        $netgsmCollector = new NetgsmDataCollector(new InMemoryRequestRecorder(true), $iysOnlyConfig);
        $netgsmCollector->collect(Request::create('/'), new Response());
        self::assertSame('iys_api_key', $netgsmCollector->getAccounts()[0]['authMode'] ?? null);
    }

    public function testTokenManagerRetainsInMemoryRotatedRefreshTokenAndExpires401RejectedTokenOnTransientFailure(): void
    {
        $clock = new MockClock('2026-12-10T10:00:00+00:00');
        $cache = new ArrayAdapter();

        $authClient = new class($clock) implements AuthClientInterface {
            /** @var list<string> */
            public array $usedRefreshTokens = [];

            public bool $shouldFailNextRefresh = false;

            private int $seq = 0;

            public function __construct(
                private readonly MockClock $clock,
            ) {
            }

            public function refreshToken(AccountConfig $account, string $refreshToken): Token
            {
                if ($this->shouldFailNextRefresh) {
                    throw new TransportException('Temporary network outage');
                }
                ++$this->seq;
                $this->usedRefreshTokens[] = $refreshToken;

                return new Token(
                    accessToken: 'jwt-' . $this->seq,
                    tokenType: 'Bearer',
                    expiresIn: 3600,
                    expiresAt: $this->clock->now()->modify('+3600 seconds'),
                    refreshToken: 'rotated-rt-' . $this->seq,
                    scope: 'sms',
                    userId: 1,
                    subUserId: 1,
                );
            }

            public function issueToken(AccountConfig $account, string $username, string $password, string $scope = 'sms'): Token
            {
                return $this->refreshToken($account, 'pwd');
            }
        };

        $manager = new TokenManager($authClient, $cache, null, $clock);
        $account = new AccountConfig(name: 'main', apiKey: 'initial-portal-api-key');

        self::assertSame('jwt-1', $manager->getAccessToken($account));

        // Simulate PSR-6 cache flush/eviction while L1 memory still holds rotated-rt-1
        $cache->clear();
        $clock->sleep(3700);
        self::assertSame('jwt-2', $manager->getAccessToken($account));
        self::assertSame(['initial-portal-api-key', 'rotated-rt-1'], $authClient->usedRefreshTokens);

        // Now simulate a 401 on jwt-2 while Auth API refresh fails transiently:
        // jwt-2 MUST be marked expired so the next getAccessToken() does not keep reusing rejected jwt-2!
        $authClient->shouldFailNextRefresh = true;
        $caughtTransient = false;
        try {
            $manager->refreshAfterUnauthorized($account, 'jwt-2');
        } catch (TransportException) {
            $caughtTransient = true;
        }
        self::assertTrue($caughtTransient);

        $authClient->shouldFailNextRefresh = false;
        self::assertSame('jwt-3', $manager->getAccessToken($account));
        self::assertSame('rotated-rt-2', array_slice($authClient->usedRefreshTokens, -1)[0]);
    }
}
