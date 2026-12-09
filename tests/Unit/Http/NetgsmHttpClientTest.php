<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\Http;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\ApiErrorCode;
use LiveUX\NetgsmBundle\Enum\RejectionReason;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\InsufficientCreditException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\ValidationException;
use LiveUX\NetgsmBundle\Http\InMemoryRequestRecorder;
use LiveUX\NetgsmBundle\Http\MultipartBodyBuilder;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClient;
use LiveUX\NetgsmBundle\Http\RateLimitInfo;
use LiveUX\NetgsmBundle\Http\RecordedRequest;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class NetgsmHttpClientTest extends TestCase
{
    public function testRetriesOnceAfter401UnauthenticatedAndEncodesQueryCorrectly(): void
    {
        $calls = [];
        $mockHttp = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'headers' => $options['normalized_headers'] ?? []];

            if (count($calls) === 1) {
                return new MockResponse(json_encode([
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'invalid or expired token',
                    'requestId' => 'req-401',
                    'timestamp' => '2026-10-01T12:00:00+03:00',
                    'violations' => null,
                ], JSON_THROW_ON_ERROR), ['http_code' => 401]);
            }

            return new MockResponse(json_encode(['count' => 0, 'page' => 0, 'reports' => []], JSON_THROW_ON_ERROR), ['http_code' => 200]);
        });

        $tokenManager = new class implements TokenManagerInterface {
            public int $refreshCount = 0;

            public function getAccessToken(AccountConfig $account, ?string $scope = null): string
            {
                return 'expired-token';
            }

            public function refreshAfterUnauthorized(AccountConfig $account, string $rejectedAccessToken, ?string $scope = null): string
            {
                ++$this->refreshCount;
                TestCase::assertSame('expired-token', $rejectedAccessToken);

                return 'fresh-token';
            }

            public function invalidate(AccountConfig $account, ?string $scope = null): void
            {
            }
        };

        $recorder = new InMemoryRequestRecorder(enabled: true);
        $client = new NetgsmHttpClient($mockHttp, $tokenManager, $recorder);
        $account = new AccountConfig(name: 'prod', apiKey: '11111111-1111-1111-1111-111111111111');

        $result = $client->request($account, 'GET', '/report', [
            'jobIds' => ['100', '200'],
            'startAt' => '2026-08-01T00:00:00+03:00',
            'page' => 0,
        ], null, ['authorization' => 'Bearer attacker-override', 'X-Custom' => 'ok']);

        self::assertSame(1, $tokenManager->refreshCount);
        self::assertCount(2, $calls);
        $retryCall = array_slice($calls, -1)[0];
        self::assertStringContainsString('jobIds=100&jobIds=200', $calls[0]['url']);
        self::assertStringContainsString('startAt=2026-08-01T00%3A00%3A00%2B03%3A00', $calls[0]['url']);
        self::assertSame(['Authorization: Bearer expired-token'], $calls[0]['headers']['authorization']);
        self::assertSame(['Authorization: Bearer fresh-token'], $retryCall['headers']['authorization']);
        self::assertSame(0, $result['count']);
        // Both initial 401 attempt and retry are visible in telemetry
        self::assertCount(2, $recorder->getRecords());
        self::assertSame(401, $recorder->getRecords()[0]->statusCode);
        self::assertSame(200, $recorder->getRecords()[1]->statusCode);
    }

    public function testMapsTypedApiErrorsStatic401AndRedactsOtpTelemetry(): void
    {
        $tokenManager = new class implements TokenManagerInterface {
            public function getAccessToken(AccountConfig $account, ?string $scope = null): string
            {
                return $account->accessToken ?? 'valid-token';
            }

            public function refreshAfterUnauthorized(AccountConfig $account, string $rejectedAccessToken, ?string $scope = null): string
            {
                TestCase::fail('Should not refresh on static access token');
            }

            public function invalidate(AccountConfig $account, ?string $scope = null): void
            {
            }
        };

        $account = new AccountConfig(name: 'prod', apiKey: 'api-key');

        // OTP, webhook headers, and directory recipients redaction/collapsing in Profiler telemetry
        $recorder = new InMemoryRequestRecorder(enabled: true);
        $otpClient = new NetgsmHttpClient(new MockHttpClient([
            new MockResponse(json_encode(['jobId' => 'otp-job-1'], JSON_THROW_ON_ERROR), ['http_code' => 202]),
            new MockResponse(json_encode(['url' => 'https://example.com/hook'], JSON_THROW_ON_ERROR), ['http_code' => 201]),
            new MockResponse(json_encode(['jobId' => 'dir-1', 'status' => 'QUEUED', 'review' => 'NONE'], JSON_THROW_ON_ERROR), ['http_code' => 202]),
        ]), $tokenManager, $recorder);
        $otpClient->request($account, 'POST', '/send/otp', [], ['sender' => 'TEST', 'recipient' => '+905321234567', 'text' => 'Secret OTP 987654']);
        $otpClient->request($account, 'POST', '/webhooks/report', [], ['url' => 'https://example.com/hook?token=TOPSECRET123&secret=MYSECRET456', 'headers' => 'X-Secret: top-secret']);
        $otpClient->request($account, 'POST', '/directory/send', [], ['sender' => 'TEST', 'text' => 'Hi', 'recipients' => ['+905321234567', '+905331234567']]);
        self::assertSame('[REDACTED OTP]', $recorder->getRecords()[0]->requestSummary['body']['text'] ?? null);
        self::assertSame('[REDACTED]', $recorder->getRecords()[1]->requestSummary['body']['headers'] ?? null);
        self::assertSame('https://example.com/hook?token=[REDACTED]&secret=[REDACTED]', $recorder->getRecords()[1]->requestSummary['body']['url'] ?? null);
        self::assertSame('[2 recipients]', $recorder->getRecords()[2]->requestSummary['body']['recipients'] ?? null);

        // JSON list error body (integer keys) must NOT crash SecretRedactor::redactObject() with TypeError, and reflected secrets are scrubbed
        self::assertSame([['error' => 'Bad key [REDACTED]']], SecretRedactor::redactObject([0 => ['error' => 'Bad key secret-key-99']], new AccountConfig(name: 'k', apiKey: 'secret-key-99')));
        $listErrRecorder = new InMemoryRequestRecorder(enabled: true);
        $listErrClient = new NetgsmHttpClient(new MockHttpClient([
            new MockResponse('["Upstream error leaking api-key-secret-123"]', ['http_code' => 502]),
            new MockResponse(json_encode(['code' => 'INTERNAL_ERROR', 'message' => 'Failed for key api-key-secret-123'], JSON_THROW_ON_ERROR), ['http_code' => 500]),
        ]), $tokenManager, $listErrRecorder);
        $secretAccount = new AccountConfig(name: 'prod', apiKey: 'api-key-secret-123');
        try {
            $listErrClient->request($secretAccount, 'GET', '/balance');
            self::fail('Expected ApiException on HTTP 502 JSON list');
        } catch (ApiException $e) {
            self::assertSame(502, $e->httpStatus);
            self::assertSame(['Upstream error leaking [REDACTED]'], $listErrRecorder->getRecords()[0]->responseSummary);
        }
        try {
            $listErrClient->request($secretAccount, 'GET', '/balance');
            self::fail('Expected ApiException on HTTP 500 reflected secret');
        } catch (ApiException $e) {
            self::assertStringNotContainsString('api-key-secret-123', $e->getMessage());
            self::assertStringNotContainsString('api-key-secret-123', (string) ($listErrRecorder->getRecords()[1]->responseSummary['message'] ?? ''));
        }

        // Dynamically issued Bearer JWT (when $account->accessToken is null) must be scrubbed if echoed without Bearer prefix
        $dynamicJwtTokenManager = new class implements TokenManagerInterface {
            public function getAccessToken(AccountConfig $account, ?string $scope = null): string
            {
                return 'eyJ.dynamic.live.jwt.secret';
            }

            public function refreshAfterUnauthorized(AccountConfig $account, string $rejectedAccessToken, ?string $scope = null): string
            {
                return 'eyJ.fresh.live.jwt.secret';
            }

            public function invalidate(AccountConfig $account, ?string $scope = null): void
            {
            }
        };
        $jwtRecorder = new InMemoryRequestRecorder(enabled: true);
        $jwtClient = new NetgsmHttpClient(new MockHttpClient([
            new MockResponse(json_encode(['code' => 'UNAUTHENTICATED', 'message' => 'Expired'], JSON_THROW_ON_ERROR), ['http_code' => 401]),
            new MockResponse(json_encode([
                'code' => 'INTERNAL_ERROR',
                'message' => 'Previous token eyJ.dynamic.live.jwt.secret revoked; new eyJ.fresh.live.jwt.secret failed',
            ], JSON_THROW_ON_ERROR), ['http_code' => 500]),
        ]), $dynamicJwtTokenManager, $jwtRecorder);
        try {
            $jwtClient->request($secretAccount, 'GET', '/balance');
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertStringNotContainsString('eyJ.dynamic.live.jwt.secret', $e->getMessage());
            self::assertStringNotContainsString('eyJ.fresh.live.jwt.secret', $e->getMessage());
            self::assertStringNotContainsString('eyJ.dynamic.live.jwt.secret', (string) ($jwtRecorder->getRecords()[1]->responseSummary['message'] ?? ''));
            self::assertStringNotContainsString('eyJ.fresh.live.jwt.secret', (string) ($jwtRecorder->getRecords()[1]->responseSummary['message'] ?? ''));
        }

        // SecretRedactor: no false redaction on query/fragment/adjacent-punctuation '@', CDATA & sibling tag safety, UTF-8 JSON_UNESCAPED_UNICODE, stdClass recursion
        self::assertSame(
            'Callback https://api.example.com?email=alice@example.com',
            SecretRedactor::scrubText('Callback https://api.example.com?email=alice@example.com'),
        );
        self::assertSame(
            'See https://api.example.com#alice@example.com',
            SecretRedactor::scrubText('See https://api.example.com#alice@example.com'),
        );
        self::assertSame(
            'Check https://ok.com,alice@example.com (https://ok.com)alice@example.com https://ok.com;alice@example.com',
            SecretRedactor::scrubText('Check https://ok.com,alice@example.com (https://ok.com)alice@example.com https://ok.com;alice@example.com'),
        );
        self::assertSame(
            'Failed https://[REDACTED]@api.netgsm.com.tr/sms',
            SecretRedactor::scrubText('Failed https://user:p@ssword@api.netgsm.com.tr/sms'),
        );
        self::assertSame(
            'password=[REDACTED]&usercode=[REDACTED]',
            SecretRedactor::scrubText('password=secret123&usercode=850000'),
        );
        self::assertSame(
            '<password enc="utf8">[REDACTED]</password><password>[REDACTED]</password><password>[REDACTED]</password><foo>keep</foo><password>[REDACTED]</password>',
            SecretRedactor::scrubText('<password enc="utf8"> <![CDATA[s1]]> </password ><password>a<![CDATA[s2]]>b</password><password><![CDATA[s3]]>extra</password><foo>keep</foo><password><![CDATA[s4]]></password>'),
        );
        $complexAcc = new AccountConfig(name: 'c', username: '8501234567', password: 'p@ss/word"1\\2');
        $basicB64 = base64_encode('8501234567:p@ss/word"1\\2');
        $scrubbedComplex = SecretRedactor::scrubText('{"detail":"p@ss\\/word\\"1\\\\2"} Basic ' . $basicB64, $complexAcc);
        self::assertStringNotContainsString('p@ss', $scrubbedComplex);
        self::assertStringNotContainsString($basicB64, $scrubbedComplex);

        $turkishAcc = new AccountConfig(name: 'tr', password: 'şifre/123');
        $turkishJson = json_encode(['err' => 'bad pass: şifre/123'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('şifre', SecretRedactor::scrubText($turkishJson, $turkishAcc));

        $redactedObj = SecretRedactor::redactObject(['params' => (object) ['0' => 'Ali', 'password' => 'supersecret123', '1' => 'token=leaked123']]);
        self::assertInstanceOf(stdClass::class, $redactedObj['params']);
        // Short (<8 char) account passwords must not mangle phone numbers / job IDs, but are still redacted as standalone tokens
        $shortPassAcc = new AccountConfig(name: 's', username: '850', password: '1234');
        self::assertSame(
            'Invalid number 905321234567 for job 123456',
            SecretRedactor::scrubText('Invalid number 905321234567 for job 123456', $shortPassAcc),
        );
        self::assertSame('Rejected pass [REDACTED] here', SecretRedactor::scrubText('Rejected pass 1234 here', $shortPassAcc));
        self::assertSame('[REDACTED]', $redactedObj['params']->password);
        self::assertSame('token=[REDACTED]', $redactedObj['params']->{'1'});

        // Disabled recorder records nothing (no telemetry summary work); enabled error recorder slices >20 rejectedItems cleanly
        $disabledRecorder = new InMemoryRequestRecorder(enabled: false);
        $disabledClient = new NetgsmHttpClient(new MockHttpClient(new MockResponse(json_encode(['jobId' => 'bulk-1'], JSON_THROW_ON_ERROR), ['http_code' => 202])), $tokenManager, $disabledRecorder);
        $disabledClient->request($account, 'POST', '/send', [], ['sender' => 'TEST', 'messages' => [['recipient' => '+905321234567', 'text' => 'Hi']]]);
        self::assertSame([], $disabledRecorder->getRecords());

        $errorRecorder = new InMemoryRequestRecorder(enabled: true);
        $manyRejected = array_map(static fn (int $i): array => ['index' => $i, 'recipient' => '+9053200000' . $i, 'reason' => 'INVALID_RECIPIENT'], range(0, 24));
        $slicedErrClient = new NetgsmHttpClient(new MockHttpClient(new MockResponse(json_encode([
            'code' => 'NO_DELIVERABLE_MESSAGES',
            'message' => 'All rejected',
            'requestId' => 'req-slice',
            'rejectedItems' => $manyRejected,
            'rejectedItemsTruncated' => false,
        ], JSON_THROW_ON_ERROR), ['http_code' => 422])), $tokenManager, $errorRecorder);
        try {
            $slicedErrClient->request($account, 'POST', '/send', [], ['sender' => 'TEST', 'messages' => [['recipient' => '+905321234567', 'text' => 'Hi']]]);
            self::fail('Expected ValidationException');
        } catch (ValidationException) {
            $recordedErr = $errorRecorder->getRecords()[0];
            self::assertSame('[1 messages]', $recordedErr->requestSummary['body']['messages'] ?? null);
            self::assertCount(20, $recordedErr->responseSummary['rejectedItems'] ?? []);
            self::assertSame('Showing 20 of 25 items', $recordedErr->responseSummary['rejectedItems_profiler_note'] ?? null);
        }

        // Static token 401 throws AuthenticationException with x-thread-id fallback without retrying
        $staticAccount = new AccountConfig(name: 'static', accessToken: 'static-jwt');
        $authFailClient = new NetgsmHttpClient(new MockHttpClient(new MockResponse(json_encode([
            'code' => 'UNAUTHENTICATED',
            'message' => 'Token invalid',
        ], JSON_THROW_ON_ERROR), ['http_code' => 401, 'response_headers' => ['x-thread-id' => 'thr-401']])), $tokenManager);

        try {
            $authFailClient->request($staticAccount, 'GET', '/senders');
            self::fail('Expected AuthenticationException');
        } catch (AuthenticationException $e) {
            self::assertSame(401, $e->httpStatus);
            self::assertSame('thr-401', $e->requestId);
        }

        // 422 NO_DELIVERABLE_MESSAGES with rejectedItems
        $clientValidation = new NetgsmHttpClient(new MockHttpClient(new MockResponse(json_encode([
            'code' => 'NO_DELIVERABLE_MESSAGES',
            'message' => 'No messages could be delivered',
            'requestId' => 'req-422',
            'timestamp' => '2026-10-01T12:00:00+03:00',
            'violations' => null,
            'rejectedItems' => [
                ['index' => 0, 'recipient' => 'invalid', 'reason' => 'INVALID_RECIPIENT'],
            ],
            'rejectedItemsTruncated' => false,
        ], JSON_THROW_ON_ERROR), ['http_code' => 422])), $tokenManager);

        try {
            $clientValidation->request($account, 'POST', '/send', [], ['sender' => 'TEST', 'messages' => []]);
            self::fail('Expected ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(ApiErrorCode::NO_DELIVERABLE_MESSAGES, $e->errorCode);
            self::assertSame('req-422', $e->requestId);
            self::assertCount(1, $e->rejectedItems);
            self::assertSame(RejectionReason::INVALID_RECIPIENT, $e->rejectedItems[0]->reason);
        }

        // 422 INSUFFICIENT_CREDIT
        $clientCredit = new NetgsmHttpClient(new MockHttpClient(new MockResponse(json_encode([
            'code' => 'INSUFFICIENT_CREDIT',
            'message' => 'Insufficient balance',
            'requestId' => 'req-credit',
            'timestamp' => '2026-10-01T12:00:00+03:00',
            'violations' => null,
        ], JSON_THROW_ON_ERROR), ['http_code' => 422])), $tokenManager);

        $this->expectException(InsufficientCreditException::class);
        try {
            $clientCredit->request($account, 'POST', '/send/otp', [], []);
        } finally {
            // Also verify 429 RateLimitException
            $clientRate = new NetgsmHttpClient(new MockHttpClient(new MockResponse(json_encode([
                'code' => 'RATE_LIMITED',
                'message' => 'Too many requests',
                'requestId' => 'req-429',
                'timestamp' => '2026-10-01T12:00:00+03:00',
                'violations' => null,
            ], JSON_THROW_ON_ERROR), [
                'http_code' => 429,
                'response_headers' => ['retry-after' => '15'],
            ])), $tokenManager);

            try {
                $clientRate->request($account, 'GET', '/balance');
                self::fail('Expected RateLimitException');
            } catch (RateLimitException $rateException) {
                self::assertSame(15, $rateException->retryAfter);
                self::assertTrue($rateException->isRetryable());
            }
        }
    }

    public function testRateLimitHttpDateMultipartSanitizationAndBoundedRecorderCounters(): void
    {
        $now = new DateTimeImmutable('Wed, 21 Oct 2026 07:28:00 GMT');
        $info = RateLimitInfo::fromResponseHeaders([
            'ratelimit-limit' => ['60'],
            'ratelimit-remaining' => ['-5'], // rejected as negative
            'retry-after' => ['Wed, 21 Oct 2026 07:28:45 GMT'],
        ], $now);

        self::assertNotNull($info);
        self::assertSame(60, $info->limit);
        self::assertNull($info->remaining);
        self::assertSame(45, $info->retryAfterSeconds);

        // Negative or non-RFC Retry-After values must NEVER be misparsed as huge delays
        self::assertNull(RateLimitInfo::fromResponseHeaders(['retry-after' => ['-5']], $now));
        self::assertNull(RateLimitInfo::fromResponseHeaders(['retry-after' => ['tomorrow']], $now));

        // Multipart CRLF & path-separator injection protection on mime & filename
        $built = MultipartBodyBuilder::build(
            ['field' => 'val'],
            ['file' => ['content' => 'DATA', 'filename' => "evil\"\r\n\\name.pdf", 'mime' => "image/png\r\nX-Injected: yes"]],
        );
        self::assertStringNotContainsString('X-Injected', $built['body']);
        self::assertStringContainsString('Content-Type: application/octet-stream', $built['body']);
        self::assertStringContainsString('filename="name.pdf"', $built['body']);

        // WhatsApp media extensions (.aac, .m4a, .amr, .opus, .3gp, .txt, .ppt, .pptx) resolve proper MIME types
        foreach ([
            'voice.aac' => 'audio/aac',
            'clip.m4a' => 'audio/mp4',
            'note.amr' => 'audio/amr',
            'msg.opus' => 'audio/ogg',
            'vid.3gp' => 'video/3gp',
            'readme.txt' => 'text/plain',
            'deck.ppt' => 'application/vnd.ms-powerpoint',
            'slides.pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ] as $filename => $expectedMime) {
            $part = MultipartBodyBuilder::build([], ['file' => ['content' => 'DATA', 'filename' => $filename]]);
            self::assertStringContainsString('Content-Type: ' . $expectedMime, $part['body']);
        }

        // Bounded recorder tracks exact totals and dropped count past 100
        $recorder = new InMemoryRequestRecorder(enabled: true);
        for ($i = 0; $i < 105; ++$i) {
            $recorder->record(new RecordedRequest('default', false, 'sms', 'GET', '/balance', 200, 10.0, $now, $i !== 0));
        }

        self::assertCount(100, $recorder->getRecords());
        self::assertSame(105, $recorder->getTotalRequestCount());
        self::assertSame(1, $recorder->getTotalErrorCount());
        self::assertSame(5, $recorder->getDroppedCount());
        self::assertSame(1050.0, $recorder->getTotalDurationMs());
    }
}
