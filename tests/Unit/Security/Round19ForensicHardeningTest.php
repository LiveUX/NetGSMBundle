<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\Security;

use DateTimeImmutable;
use DateTimeZone;
use LiveUX\NetgsmBundle\Auth\AuthClient;
use LiveUX\NetgsmBundle\Auth\AuthClientInterface;
use LiveUX\NetgsmBundle\Auth\Token;
use LiveUX\NetgsmBundle\Auth\TokenManager;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Bridge\Notifier\NetgsmOptions;
use LiveUX\NetgsmBundle\Bridge\Notifier\NetgsmTransportFactory;
use LiveUX\NetgsmBundle\Command\CliOptionParser;
use LiveUX\NetgsmBundle\Command\TemplatesCommand;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\DataCollector\LiveUXHubDataCollector;
use LiveUX\NetgsmBundle\Enum\FailReason;
use LiveUX\NetgsmBundle\Enum\Operator;
use LiveUX\NetgsmBundle\Event\BeforeSmsSendEvent;
use LiveUX\NetgsmBundle\Event\InboundSmsWebhookEvent;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\InvalidPhoneNumberException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Fax\Request\SendFaxRequest;
use LiveUX\NetgsmBundle\Http\HttpTransportHelper;
use LiveUX\NetgsmBundle\Http\LegacyHttpClientInterface;
use LiveUX\NetgsmBundle\Http\MultipartBodyBuilder;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClientInterface;
use LiveUX\NetgsmBundle\Http\WhatsAppHttpClient;
use LiveUX\NetgsmBundle\Iys\Request\SaveIysWebhookRequest;
use LiveUX\NetgsmBundle\Landline\LandlineClient;
use LiveUX\NetgsmBundle\NetgsmManager;
use LiveUX\NetgsmBundle\Sms\Request\SendOtpRequest;
use LiveUX\NetgsmBundle\Sms\Request\WebhookRegistrationRequest;
use LiveUX\NetgsmBundle\Sms\Response\BalanceEntry;
use LiveUX\NetgsmBundle\Sms\Response\ReportEntry;
use LiveUX\NetgsmBundle\Sms\Response\StatEntry;
use LiveUX\NetgsmBundle\Sms\Response\WebhookResponse;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\PhoneNumberNormalizer;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use LiveUX\NetgsmBundle\Util\UploadFileValidator;
use LiveUX\NetgsmBundle\Util\UrlValidator;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartDynamicVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\StartVoiceMessageRequest;
use LiveUX\NetgsmBundle\VoiceMessage\Request\VoiceScenarioStep;
use LiveUX\NetgsmBundle\Webhook\Controller\WebhookController;
use LiveUX\NetgsmBundle\Webhook\WebhookHeaderVerifier;
use LiveUX\NetgsmBundle\Webhook\WebhookPayloadParser;
use LiveUX\NetgsmBundle\WhatsApp\Enum\WhatsAppMediaType;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppMediaRequest;
use LiveUX\NetgsmBundle\WhatsApp\Request\SendWhatsAppTemplateRequest;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Notifier\Exception\IncompleteDsnException;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

final class Round19ForensicHardeningTest extends TestCase
{
    public function testVarDumperCastersNeverExposeRawSecretsOrOtpCodesAcrossAllSensitiveClasses(): void
    {
        $secretApiKey = 'sec-api-99887766-5544';
        $secretIysKey = 'sec-iys-11223344-5566';
        $secretPassword = 'UltraSecretPassword!99';
        $secretJwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.signatureSecret';
        $secretRefresh = 'rot-refresh-token-778899';
        $secretOtp = 'OTP-CODE-948271';
        $secretWaOtp = 'WA-OTP-615243';
        $secretHookToken = 'hookQueryTokenSecret88';
        $secretHeaderVal = 'X-Hook-Auth: headerTopSecret99';

        $account = new AccountConfig(
            name: 'prod',
            apiKey: $secretApiKey,
            username: '8501112233',
            password: $secretPassword,
            accessToken: $secretJwt,
            iysApiKey: $secretIysKey,
        );
        $config = new NetgsmConfig(
            defaultAccount: 'prod',
            accounts: ['prod' => $account],
            reportWebhookHeader: $secretHeaderVal,
        );
        $token = new Token($secretJwt, 'Bearer', 3600, new DateTimeImmutable('+1 hour'), $secretRefresh, 'sms', 1, 1);
        $otpReq = new SendOtpRequest('05321234567', 'Kodunuz: ' . $secretOtp);
        $beforeOtpEvent = new BeforeSmsSendEvent('prod', false, 'send_otp', $otpReq, ['sender' => 'BRAND', 'recipient' => '+905321234567', 'text' => 'Kodunuz: ' . $secretOtp]);
        $hookReq = new WebhookRegistrationRequest('https://example.com/hook?key=' . $secretHookToken, $secretHeaderVal);
        $hookRes = new WebhookResponse('https://example.com/hook?key=' . $secretHookToken, $secretHeaderVal, new DateTimeImmutable());
        $iysHookReq = new SaveIysWebhookRequest('https://example.com/iys?key=' . $secretHookToken, 12345);
        $waTplReq = new SendWhatsAppTemplateRequest('905321234567', 'netgsm_verify_code', 'tr', [
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $secretWaOtp]]],
        ]);
        $voiceReq = new StartVoiceMessageRequest(['5321234567'], text: 'Merhaba', webhookUrl: 'https://example.com/voice?key=' . $secretHookToken);
        $dynVoiceReq = new StartDynamicVoiceMessageRequest([new VoiceScenarioStep(1, text: 'Merhaba')], ['5321234567'], webhookUrl: 'https://example.com/voice?key=' . $secretHookToken);

        $cloner = new VarCloner();
        $dumper = new CliDumper();
        $dump = (string) $dumper->dump($cloner->cloneVar([
            $account,
            $config,
            $token,
            $otpReq,
            $beforeOtpEvent,
            $hookReq,
            $hookRes,
            $iysHookReq,
            $waTplReq,
            $voiceReq,
            $dynVoiceReq,
        ]), true);

        foreach ([
            $secretApiKey,
            $secretIysKey,
            $secretPassword,
            $secretJwt,
            $secretRefresh,
            $secretOtp,
            $secretWaOtp,
            $secretHookToken,
            'headerTopSecret99',
        ] as $forbiddenPlaintext) {
            self::assertStringNotContainsString($forbiddenPlaintext, $dump);
        }
        self::assertStringContainsString('[REDACTED OTP]', $dump);
        self::assertStringContainsString('[REDACTED]', $dump);
    }

    public function testUrlValidatorBlocksIpv6TransitionPrefixesTrailingDotsAndTraversalSegments(): void
    {
        $ssrfUrls = [
            'https://[64:ff9b::a9fe:a9fe]/hook',      // NAT64 -> 169.254.169.254 AWS/GCP IMDS
            'https://[64:ff9b:1::a9fe:a9fe]/hook',    // Local NAT64 -> 169.254.169.254
            'https://[::a9fe:a9fe]/hook',             // IPv4-compatible -> 169.254.169.254
            'https://[::7f00:1]/hook',                // IPv4-compatible -> 127.0.0.1
            'https://[2002:a9fe:a9fe::1]/hook',       // 6to4 -> 169.254.169.254
            'https://[2002:7f00:0001::1]/hook',       // 6to4 -> 127.0.0.1
            'https://localhost./hook',                // Trailing-dot FQDN loopback
            'https://sub.localhost./hook',
            'https://metadata.google.internal./hook', // Trailing-dot GCP metadata
            'https://api.service.internal./hook',     // Trailing-dot internal TLD
            'https://printer.local./hook',
            'https://instance-data/latest/meta-data',
            'https://192.0.2.10/hook',                // RFC 5737 TEST-NET-1
            'https://198.51.100.10/hook',             // RFC 5737 TEST-NET-2
            'https://203.0.113.10/hook',              // RFC 5737 TEST-NET-3
            'https://240.0.0.1/hook',                 // Class E reserved
            'https://example.com:/hook',              // Empty port suffix
        ];

        foreach ($ssrfUrls as $url) {
            $blocked = false;
            try {
                UrlValidator::assertPublicHttpUrl($url, 'Callback URL');
            } catch (ConfigurationException) {
                $blocked = true;
            }
            self::assertTrue($blocked, 'Expected SSRF block for URL: ' . $url);
        }

        foreach ([
            'https://ext-api.netgsm.com.tr/sms/v3/../admin',
            'https://ext-api.netgsm.com.tr/sms/%2e%2e/admin',
            'https://[64:ff9b::a9fe:a9fe]/sms/v3',
            'http://[2002:7f00:0001::1]/sms/v3',
            'https://ext-api.netgsm.com.tr:/sms/v3',
        ] as $badBaseUrl) {
            $blockedBase = false;
            try {
                UrlValidator::assertBaseUrl($badBaseUrl, 'sms_base_url');
            } catch (ConfigurationException) {
                $blockedBase = true;
            }
            self::assertTrue($blockedBase, 'Expected base URL rejection for: ' . $badBaseUrl);
        }

        // Valid loopback http:// still works for local mock test servers
        self::assertSame('http://localhost:8080/mock', UrlValidator::assertBaseUrl('http://localhost:8080/mock/', 'sms_base_url'));

        // HttpTransportHelper::assertSafePath blocks percent-encoded traversal and slashes
        foreach (['/%2e%2e/admin', '/send%2f..%2fcancel', '/send%00'] as $badSubPath) {
            $blockedPath = false;
            try {
                HttpTransportHelper::assertSafePath($badSubPath, 'SMS');
            } catch (ConfigurationException) {
                $blockedPath = true;
            }
            self::assertTrue($blockedPath, 'Expected path block for: ' . $badSubPath);
        }
    }

    public function testOutboundTransportsEnforceZeroRedirectsBoundedStreamingAndExtraSecretScrubbing(): void
    {
        $capturedOptions = [];
        $mockHttp = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedOptions): MockResponse {
            $capturedOptions[] = $options;

            if (str_contains($url, '/auth/v3')) {
                // Exceeds 1 MB Auth response limit via Content-Length
                return new MockResponse(str_repeat('A', 2_097_152), [
                    'http_code' => 200,
                    'response_headers' => ['Content-Length: 2097152'],
                ]);
            }

            if (str_contains($url, '/whatsapp')) {
                // Echoes WhatsApp OTP code in upstream error body
                return new MockResponse('{"status":false,"message":"Template param 839201 rejected by Meta"}', ['http_code' => 400]);
            }

            // Streaming chunk overflow without Content-Length header
            return new MockResponse([str_repeat('A', 600_000), str_repeat('B', 600_000)]);
        });

        $account = new AccountConfig(name: 'sec', apiKey: 'api-key-uuid-1234', username: '8501112233', password: 'pw123456');
        $authClient = new AuthClient($mockHttp);

        $caughtAuthOversize = false;
        try {
            $authClient->refreshToken($account, 'api-key-uuid-1234');
        } catch (TransportException $e) {
            $caughtAuthOversize = str_contains($e->getMessage(), 'exceeded');
        }
        self::assertTrue($caughtAuthOversize);
        self::assertSame(0, $capturedOptions[0]['max_redirects'] ?? null);
        self::assertGreaterThanOrEqual(30.0, $capturedOptions[0]['max_duration'] ?? 0.0);

        // WhatsApp OTP template parameter is scrubbed from error exception
        $waHttp = new WhatsAppHttpClient($mockHttp);
        try {
            $waHttp->requestJson($account, 'POST', '/messages/template', [
                'to' => '905321234567',
                'template' => [
                    'name' => 'netgsm_verify_code',
                    'components' => [
                        ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => '839201']]],
                    ],
                ],
            ]);
            self::fail('Expected WhatsApp ApiException.');
        } catch (ApiException $e) {
            self::assertStringNotContainsString('839201', $e->getMessage());
            self::assertStringContainsString('[REDACTED]', $e->getMessage());
        }

        // Chunked streaming response exceeding maxBytes cancels immediately
        $smallCapResp = $mockHttp->request('GET', 'https://ext-api.netgsm.com.tr/sms/v3/senders');
        $caughtStreamOverflow = false;
        try {
            HttpTransportHelper::readBoundedResponse($mockHttp, $smallCapResp, 5.0, 1_000_000, 'SMS', 'GET', '/senders');
        } catch (TransportException) {
            $caughtStreamOverflow = true;
        }
        self::assertTrue($caughtStreamOverflow);
        self::assertTrue((bool) $smallCapResp->getInfo('canceled'));
    }

    public function testLandlineBlocksUtf7XmlDeclarationEntityBombAndParsesCaseInsensitiveMeta(): void
    {
        $account = new AccountConfig(name: 'll', username: '8501112233', password: 'pw123456');

        // UTF-7 encoded <!DOCTYPE / <!ENTITY bypasses ASCII "<!DOCTYPE" regex unless non-UTF-8 encoding declarations are rejected
        $utf7Bomb = "<?xml version='1.0' encoding='UTF-7'?>+ADw-!DOCTYPE foo [+ADw-!ENTITY xxe 'BOMB'+AD4-]+AD4-+ADw-main/+AD4-";
        $stubBomb = $this->createLegacyXmlStub($utf7Bomb);
        $landlineBomb = new LandlineClient($account, $stubBomb);

        $caughtUtf7 = false;
        try {
            $landlineBomb->getCallDetails();
        } catch (TransportException $e) {
            $caughtUtf7 = str_contains($e->getMessage(), 'unsupported encoding');
        }
        self::assertTrue($caughtUtf7);

        // Case-insensitive <META><TOTALRECORD>5</TOTALRECORD></META> parsing
        $upperMetaXml = '<?xml version="1.0" encoding="UTF-8"?><MAIN><CDR><caller>0532</caller><called>0850</called><date>2026</date><duration>12</duration><call_status>1</call_status></CDR><META><TOTALRECORD>42</TOTALRECORD><CURRENTPAGE>2</CURRENTPAGE><PERPAGE>25</PERPAGE></META></MAIN>';
        $res = (new LandlineClient($account, $this->createLegacyXmlStub($upperMetaXml)))->getCallDetails();
        self::assertCount(1, $res->entries);
        self::assertSame(42, $res->totalRecord);
        self::assertSame(2, $res->currentPage);
        self::assertSame(25, $res->perPage);
    }

    public function testUploadValidatorBlocksMixedSlashUncNtfsAdsSensitiveFilesAndDetectsToctouSwap(): void
    {
        foreach ([
            '\\/attacker.local\\share\\voice.wav',
            '/\\attacker.local/share/voice.wav',
            'C:relative_secret.wav',
            'C:\\temp\\audio.wav:hidden_stream.wav',
            '/tmp/audio.wav:ads',
        ] as $unsafePath) {
            $blocked = false;
            try {
                UploadFileValidator::assertSafeLocalPathSyntax($unsafePath, 'TestUpload');
            } catch (ConfigurationException) {
                $blocked = true;
            }
            self::assertTrue($blocked, 'Expected local path syntax block for: ' . $unsafePath);
        }

        // Sensitive server extensions (.env, .php, .sqlite) blocked even when allowedExtensions is empty (e.g. WhatsApp DOCUMENT)
        $tmpEnv = sys_get_temp_dir() . '/liveux_r19_secret.php';
        file_put_contents($tmpEnv, '<?php echo "secret";');
        try {
            $caughtPhp = false;
            try {
                UploadFileValidator::validate($tmpEnv, 'report.pdf', [], 1024 * 1024, 'WhatsAppDoc');
            } catch (ConfigurationException) {
                $caughtPhp = true;
            }
            self::assertTrue($caughtPhp);
        } finally {
            @unlink($tmpEnv);
        }

        // Raw fileContent with .env filename also rejected on SendWhatsAppMediaRequest
        $caughtRawEnv = false;
        try {
            new SendWhatsAppMediaRequest('905321234567', WhatsAppMediaType::DOCUMENT, fileContent: 'APP_SECRET=1', filename: '.env.local');
        } catch (ConfigurationException) {
            $caughtRawEnv = true;
        }
        self::assertTrue($caughtRawEnv);

        // TOCTOU file replacement (> threshold) detected via mismatched expectedIno/expectedDev on streaming open
        $tmpLarge = sys_get_temp_dir() . '/liveux_r19_stream_' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($tmpLarge, str_repeat('X', 2048));
        try {
            $spec = UploadFileValidator::validateAndResolve($tmpLarge, 'doc.pdf', ['pdf'], 10_000_000, 'Test', eagerReadMaxBytes: 0);
            $spec['expectedIno'] = $spec['expectedIno'] + 999999; // Simulate atomic rename/symlink inode swap
            $multipart = MultipartBodyBuilder::buildStreamable(['to' => '905321234567'], ['file' => $spec], streamThresholdBytes: 512);
            self::assertIsCallable($multipart['body']);
            $caughtToctou = false;
            try {
                while (($multipart['body'])(1024) !== '') {
                }
            } catch (TransportException $e) {
                $caughtToctou = str_contains($e->getMessage(), 'TOCTOU');
            } finally {
                ($multipart['close'])();
            }
            self::assertTrue($caughtToctou);
        } finally {
            @unlink($tmpLarge);
        }
    }

    public function testSecretRedactorHandlesLargeEscapedJsonNumericSecretsXmlUrlTagsAndCycles(): void
    {
        // Numeric 6-digit PIN + string API key must not throw TypeError in uksort(int|string)
        $account = new AccountConfig(name: 'pin_acc', apiKey: 'my-secret-api-key', password: '123456');
        $largeJson = '{"password":"' . str_repeat('\\"', 6000) . 'nestedSecret","pin":654321,"url":"<url>https://app.example.com/voice?sig=myVoiceSig99#frag</url>"}';
        $scrubbed = SecretRedactor::scrubText($largeJson, $account, ['123456']);

        self::assertStringNotContainsString('nestedSecret', $scrubbed);
        self::assertStringNotContainsString('654321', $scrubbed);
        self::assertStringNotContainsString('myVoiceSig99', $scrubbed);
        self::assertStringContainsString('sig=[REDACTED]', $scrubbed);

        // Escaped JSON string inside upstream error body & standalone JWT
        $escapedErr = '{"detail":"Upstream echoed {\\"password\\":\\"escapedPass77\\",\\"ok\\":false} with Bearer eyJhbGciOiJIUzI1NiJ9.eyJ1c2VyIjoxfQ.sigPart123456"}';
        $scrubbedEscaped = SecretRedactor::scrubText($escapedErr);
        self::assertStringNotContainsString('escapedPass77', $scrubbedEscaped);
        self::assertStringNotContainsString('sigPart123456', $scrubbedEscaped);

        // Circular stdClass graph in redactObject terminates cleanly without infinite recursion
        $a = new stdClass();
        $b = new stdClass();
        $a->peer = $b;
        $a->password = 'secret';
        $b->peer = $a;
        $redactedGraph = SecretRedactor::redactObject(['node' => $a]);
        self::assertInstanceOf(stdClass::class, $redactedGraph['node']);
        self::assertSame('[REDACTED]', $redactedGraph['node']->password);
    }

    public function testWebhookHardeningBlocksAmbientHeadersDuplicateLengthsNulBytesAndSupportsPipes(): void
    {
        // Ambient headers (Host, Content-Type, User-Agent, X-Forwarded-For) cannot be used as webhook auth secrets
        $verifier = new WebhookHeaderVerifier();
        foreach (['Host: example.com', 'Content-Type: application/json', 'User-Agent: Netgsm', 'X-Forwarded-For: 1.2.3.4'] as $ambient) {
            $caughtAmbient = false;
            try {
                $verifier->verify(Request::create('/webhooks/netgsm/report', 'POST'), $ambient);
            } catch (ConfigurationException) {
                $caughtAmbient = true;
            }
            self::assertTrue($caughtAmbient, 'Expected ConfigurationException for ambient header: ' . $ambient);
        }

        // Semicolon query HPP (?token=secret;token=evil) rejected
        $caughtSemi = false;
        try {
            $verifier->verify(Request::create('/webhooks/netgsm/voice?token=secret;token=evil', 'POST'), 'query:token=secret');
        } catch (\LiveUX\NetgsmBundle\Exception\WebhookAuthenticationException) {
            $caughtSemi = true;
        }
        self::assertTrue($caughtSemi);

        $config = new NetgsmConfig('default', [], webhooksEnabled: true, inboxWebhookHeader: 'X-Webhook-Token: valid-secret');
        $dispatcher = new EventDispatcher();
        $downstreamContent = null;
        $dispatcher->addListener(InboundSmsWebhookEvent::class, static function (InboundSmsWebhookEvent $e) use (&$downstreamContent): void {
            $downstreamContent = $e->httpRequest->getContent();
        });
        $controller = new WebhookController($config, $verifier, new WebhookPayloadParser(), $dispatcher);

        // Non-seekable pipe stream works without offset error AND caches body for downstream $request->getContent()
        $sockets = stream_socket_pair(\DIRECTORY_SEPARATOR === '\\' ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($sockets);
        $validPayload = json_encode([
            'messageId' => 'm-pipe-1',
            'messageDateTime' => '2026-10-01 12:00:00',
            'sourceNumber' => '+905321234567',
            'content' => 'TEST',
            'subscriberNumber' => '8500000000',
        ], JSON_THROW_ON_ERROR);
        fwrite($sockets[0], $validPayload);
        fclose($sockets[0]);

        try {
            $pipeReq = Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], ['HTTP_X_WEBHOOK_TOKEN' => 'valid-secret']);
            (new ReflectionProperty(Request::class, 'content'))->setValue($pipeReq, $sockets[1]);
            $pipeResp = $controller->inbox($pipeReq);
            self::assertSame(200, $pipeResp->getStatusCode());
            self::assertSame($validPayload, $downstreamContent);
            self::assertStringContainsString('no-store', (string) $pipeResp->headers->get('Cache-Control'));
            self::assertSame('nosniff', $pipeResp->headers->get('X-Content-Type-Options'));
        } finally {
            if (is_resource($sockets[1])) {
                fclose($sockets[1]);
            }
        }

        // Duplicate Content-Length -> 400; Duplicate Content-Type -> 415; JSON \u0000 NUL byte in content -> 400
        $dupLenReq = Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], ['HTTP_X_WEBHOOK_TOKEN' => 'valid-secret'], $validPayload);
        $dupLenReq->headers->set('Content-Length', [(string) strlen($validPayload), '999']);
        self::assertSame(400, $controller->inbox($dupLenReq)->getStatusCode());

        $dupCtReq = Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], ['HTTP_X_WEBHOOK_TOKEN' => 'valid-secret'], $validPayload);
        $dupCtReq->headers->set('Content-Type', ['application/json', 'text/plain']);
        self::assertSame(415, $controller->inbox($dupCtReq)->getStatusCode());

        $nulBody = '{"messageId":"m1","messageDateTime":"","sourceNumber":"532","content":"bad\\u0000sql","subscriberNumber":"850"}';
        $nulReq = Request::create('/webhooks/netgsm/inbox', 'POST', [], [], [], ['HTTP_X_WEBHOOK_TOKEN' => 'valid-secret'], $nulBody);
        self::assertSame(400, $controller->inbox($nulReq)->getStatusCode());
    }

    public function testTokenManagerNonBlockingLeewayRefreshTransientFallbackAndPinnedDefaultLru(): void
    {
        $clock = new MockClock('2026-12-11T10:00:00+00:00');
        $cache = new ArrayAdapter();
        $authClient = new class($clock) implements AuthClientInterface {
            private int $refreshCalls = 0;

            private bool $failRefresh = false;

            public function __construct(
                private readonly MockClock $clock,
            ) {
            }

            public function getRefreshCalls(): int
            {
                return $this->refreshCalls;
            }

            public function setFailRefresh(bool $fail): void
            {
                $this->failRefresh = $fail;
            }

            public function refreshToken(AccountConfig $account, string $refreshToken): Token
            {
                ++$this->refreshCalls;
                if ($this->failRefresh) {
                    throw new TransportException('Auth API temporary 503 timeout');
                }

                return new Token(
                    accessToken: 'jwt-' . $account->name . '-' . $this->refreshCalls,
                    tokenType: 'Bearer',
                    expiresIn: 3600,
                    expiresAt: $this->clock->now()->modify('+3600 seconds'),
                    refreshToken: 'rt-' . $this->refreshCalls,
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

        $store = new class implements PersistingStoreInterface {
            private bool $heldBySibling = false;

            public function setHeldBySibling(bool $held): void
            {
                $this->heldBySibling = $held;
            }

            public function save(Key $key): void
            {
                if ($this->heldBySibling) {
                    throw new \Symfony\Component\Lock\Exception\LockConflictedException();
                }
            }

            public function delete(Key $key): void
            {
            }

            public function exists(Key $key): bool
            {
                return $this->heldBySibling;
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
            }
        };

        $tokenManager = new TokenManager($authClient, $cache, new LockFactory($store), $clock);
        $defaultAcc = new AccountConfig(name: 'default', apiKey: 'key-default', tokenLeeway: 300);

        // Initial token issued (expires at +3600s)
        $t1 = $tokenManager->getAccessToken($defaultAcc);
        self::assertSame('jwt-default-1', $t1);
        self::assertSame(1, $authClient->getRefreshCalls());

        // Advance into soft leeway window (+3400s -> 200s remaining > 5s hard safety margin)
        $clock->sleep(3400);

        // 1. Sibling worker already holds lock -> returns still-valid soft-expired token immediately (0 auth calls!)
        $store->setHeldBySibling(true);
        $t2 = $tokenManager->getAccessToken($defaultAcc);
        self::assertSame('jwt-default-1', $t2);
        self::assertSame(1, $authClient->getRefreshCalls());

        // 2. Lock becomes free, but Auth API has transient network outage -> falls back to still-valid jwt-default-1!
        $store->setHeldBySibling(false);
        $authClient->setFailRefresh(true);
        $t3 = $tokenManager->getAccessToken($defaultAcc);
        self::assertSame('jwt-default-1', $t3);
        self::assertSame(2, $authClient->getRefreshCalls());

        // 3. Past hard expiry (+250s more -> expired by 50s), transient failure MUST throw
        $clock->sleep(250);
        $caughtHardExpired = false;
        try {
            $tokenManager->getAccessToken($defaultAcc);
        } catch (TransportException) {
            $caughtHardExpired = true;
        }
        self::assertTrue($caughtHardExpired);

        // 4. Recovery issues fresh token, and 'default' stays pinned in L1 memory even after 70 multi-tenant accounts
        $authClient->setFailRefresh(false);
        $t4 = $tokenManager->getAccessToken($defaultAcc);
        self::assertSame('jwt-default-4', $t4);
        $callsBeforeTenants = $authClient->getRefreshCalls();
        for ($i = 1; $i <= 70; ++$i) {
            $tenant = new AccountConfig(name: 'tenant_' . $i, apiKey: 'tenant-key-' . $i);
            $tokenManager->getAccessToken($tenant);
        }
        $cache->clear(); // Clear L2 so only L1 can satisfy 'default' without calling AuthClient!
        $t5 = $tokenManager->getAccessToken($defaultAcc);
        self::assertSame('jwt-default-4', $t5);
        self::assertSame($callsBeforeTenants + 70, $authClient->getRefreshCalls());

        // NetgsmManager pools multiple ad-hoc AccountConfig objects sharing the same name 'dynamic' without thrashing
        $netgsmConfig = new NetgsmConfig('default', ['default' => $defaultAcc]);
        $netgsmManager = new NetgsmManager($netgsmConfig, $this->createStub(NetgsmHttpClientInterface::class), $this->createStub(TokenManagerInterface::class));
        $dynA = new AccountConfig(name: 'dynamic', apiKey: 'key-a', defaultSender: 'A');
        $dynB = new AccountConfig(name: 'dynamic', apiKey: 'key-b', defaultSender: 'B');
        $clientA1 = $netgsmManager->sms($dynA);
        $clientB1 = $netgsmManager->sms($dynB);
        self::assertNotSame($clientA1, $clientB1);
        self::assertSame($clientA1, $netgsmManager->sms($dynA));
        self::assertSame($clientB1, $netgsmManager->sms($dynB));
    }

    public function testDtoEdgeCasesTurkishFoldingNanGuardsUnknownEnumFallbacksAndCliSanitization(): void
    {
        // Turkish I / ı / İ case-folding in BalanceEntry::normalizeName()
        self::assertSame(
            BalanceEntry::normalizeName('YURTDIŞI SMS'),
            BalanceEntry::normalizeName('Yurtdışı SMS'),
        );
        self::assertTrue((new BalanceEntry('100', 100.0, 'KREDI BAKIYE'))->isCreditBalance());
        self::assertTrue((new BalanceEntry('100', 100.0, 'KREDİ BAKİYE'))->isCreditBalance());

        // Non-finite NAN / INF rejected or safely ignored across PayloadCaster, BalanceEntry, and LiveUXHubDataCollector
        self::assertSame('', PayloadCaster::toString(\NAN));
        self::assertNull(PayloadCaster::toNullableString(\INF));
        self::assertSame(['ok'], PayloadCaster::toStringList(['ok', \NAN, \INF]));
        self::assertSame('', BalanceEntry::fromArray(['amount' => \NAN, 'balance_name' => 'SMS'])->amountRaw);

        $hub = new LiveUXHubDataCollector();
        $hubSummary = $hub->summarize(new class {
            /**
             * @return array<string, mixed>
             */
            public function getLiveuxProfilerSummary(): array
            {
                return ['metrics' => [['label' => 'Latency', 'value' => \NAN], ['label' => 'Active', 'value' => true]]];
            }
        }, 'Netgsm');
        self::assertSame('', $hubSummary['metrics'][0]['value']);
        self::assertSame('true', $hubSummary['metrics'][1]['value']);

        // Unrecognized non-empty operator / failReason strings map to ::UNKNOWN (while null/"" stay null)
        $rep = ReportEntry::fromArray(['jobId' => '1', 'operator' => 'NEW_FUTURE_MVNO', 'failReason' => 'NEW_FUTURE_REASON']);
        self::assertSame(Operator::UNKNOWN, $rep->operator);
        self::assertSame(FailReason::UNKNOWN, $rep->failReason);
        self::assertNull(ReportEntry::fromArray(['jobId' => '1', 'operator' => '', 'failReason' => null])->operator);
        self::assertSame(FailReason::UNKNOWN, StatEntry::fromArray(['failReason' => 'FUTURE_STAT_REASON'])->failReason);

        // AccountConfig: scope === iysScope must NOT let iysApiKey hijack default SMS apiKey
        $sharedScopeAcc = new AccountConfig(name: 's', apiKey: 'primary-sms-key', scope: 'sms', iysApiKey: 'dedicated-iys-key', iysScope: 'sms');
        self::assertSame('primary-sms-key', $sharedScopeAcc->getEffectiveApiKey());

        // SendFaxRequest rejects sub-minute schedule windows that collapse to identical dmYHi timestamps
        $caughtSubMinuteFax = false;
        try {
            new SendFaxRequest(
                'fax-ref-1',
                ['3121234567'],
                new DateTimeImmutable('2026-10-01 10:00:05', new DateTimeZone('Europe/Istanbul')),
                new DateTimeImmutable('2026-10-01 10:00:45', new DateTimeZone('Europe/Istanbul')),
            );
        } catch (ConfigurationException) {
            $caughtSubMinuteFax = true;
        }
        self::assertTrue($caughtSubMinuteFax);

        // PhoneNumberNormalizer scrubs secrets/newlines in exception messages and enforces length cap
        try {
            PhoneNumberNormalizer::toSmsRecipient("bad\r\npassword=MySecret99");
            self::fail('Expected InvalidPhoneNumberException.');
        } catch (InvalidPhoneNumberException $e) {
            self::assertStringNotContainsString('MySecret99', $e->getMessage());
            self::assertStringNotContainsString("\n", $e->getMessage());
        }

        // NetgsmOptions length limits & NetgsmTransportFactory DSN IMDS host rejection as IncompleteDsnException
        $caughtLongApp = false;
        try {
            new NetgsmOptions(appName: str_repeat('A', 51));
        } catch (ConfigurationException) {
            $caughtLongApp = true;
        }
        self::assertTrue($caughtLongApp);

        $caughtImdsDsn = false;
        try {
            (new NetgsmTransportFactory())->create(new Dsn('netgsm://api-key@169.254.169.254'));
        } catch (IncompleteDsnException) {
            $caughtImdsDsn = true;
        }
        self::assertTrue($caughtImdsDsn);

        // CLI terminal escape / OSC-52 / Console tag injection neutralized in CliOptionParser & TemplatesCommand
        $malicious = "\x1B]52;c;ZXY=\x07\x1B[31m<error>FAKE_ERROR</error>\u{202E}RLO";
        $sanitized = CliOptionParser::sanitizeOutput($malicious);
        self::assertStringNotContainsString("\x1B", $sanitized);
        self::assertStringNotContainsString("\x07", $sanitized);
        self::assertStringNotContainsString("\u{202E}", $sanitized);

        $fakeSmsHttp = new class($malicious) implements NetgsmHttpClientInterface {
            public function __construct(private readonly string $payload)
            {
            }

            public function request(AccountConfig $account, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): array
            {
                return [
                    'total' => 1,
                    'page' => 0,
                    'totalPages' => 1,
                    'templates' => [['templateId' => 1, 'type' => 'OTP', 'public' => false, 'content' => $this->payload, 'parameters' => []]],
                ];
            }
        };
        $cfg = new NetgsmConfig('default', ['default' => new AccountConfig('default', apiKey: 'k')]);
        $mgr = new NetgsmManager($cfg, $fakeSmsHttp, $this->createStub(TokenManagerInterface::class));
        $tester = new CommandTester(new TemplatesCommand($mgr, $cfg));
        self::assertSame(0, $tester->execute([]));
        self::assertStringNotContainsString("\x1B]52;", $tester->getDisplay());
    }

    private function createLegacyXmlStub(string $xml): LegacyHttpClientInterface
    {
        return new class($xml) implements LegacyHttpClientInterface {
            public function __construct(private readonly string $xml)
            {
            }

            public function postXml(AccountConfig $account, string $api, string $path, string $xml): string
            {
                return $this->xml;
            }

            public function postJson(AccountConfig $account, string $api, string $path, array $payload): string
            {
                return $this->xml;
            }

            public function postQuery(AccountConfig $account, string $api, string $path, array $query): string
            {
                return $this->xml;
            }

            public function postMultipart(AccountConfig $account, string $api, string $path, array $fields, array $files = []): string
            {
                return $this->xml;
            }
        };
    }
}
