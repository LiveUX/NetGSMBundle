<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\Auth;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Auth\AuthClient;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\AuthErrorCode;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Http\InMemoryRequestRecorder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AuthClientTest extends TestCase
{
    public function testRefreshTokenAndIssueTokenSucceedAndRedactSecretsInTelemetry(): void
    {
        $captured = [];

        $mockHttp = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame(['Accept: application/json, application/problem+json'], $options['normalized_headers']['accept'] ?? null);
            $captured[] = ['url' => $url, 'body' => (string) ($options['body'] ?? '')];

            return new MockResponse(json_encode([
                'access_token' => 'jwt-secret-token',
                'token_type' => 'Bearer',
                'expires_in' => 86400,
                'refresh_token' => '22222222-2222-2222-2222-222222222222',
                'scope' => 'sms',
                'user_id' => 100001,
                'sub_user_id' => 2,
            ], JSON_THROW_ON_ERROR), [
                'http_code' => 200,
                'response_headers' => [
                    'content-type' => 'application/json',
                    'ratelimit-limit' => '60',
                    'ratelimit-remaining' => '59',
                    'x-thread-id' => 'thread-abc',
                ],
            ]);
        });

        $clock = new MockClock(new DateTimeImmutable('2026-10-01T10:00:00+03:00'));
        $recorder = new InMemoryRequestRecorder(enabled: true);
        $client = new AuthClient($mockHttp, $clock, $recorder);

        $account = new AccountConfig(
            name: 'prod',
            sandbox: false,
            apiKey: '11111111-1111-1111-1111-111111111111',
        );

        $token = $client->refreshToken($account, '11111111-1111-1111-1111-111111111111');

        self::assertSame('https://ext-api.netgsm.com.tr/auth/v3/token/refresh', $captured[0]['url']);
        self::assertSame('{"refresh_token":"11111111-1111-1111-1111-111111111111"}', $captured[0]['body']);
        self::assertSame('jwt-secret-token', $token->accessToken);
        self::assertSame('22222222-2222-2222-2222-222222222222', $token->refreshToken);
        self::assertSame(100001, $token->userId);
        self::assertSame(2, $token->subUserId);

        // Also test issueToken (Sandbox password grant)
        $sandbox = new AccountConfig(name: 'sb', sandbox: true, username: '8500000000', password: 'password001');
        $sandboxToken = $client->issueToken($sandbox, '8500000000', 'password001', 'sms');
        self::assertCount(2, $captured);
        $secondAuthCall = array_slice($captured, -1)[0];
        self::assertSame('https://ext-sandbox.netgsm.com.tr/auth/v3/token', $secondAuthCall['url']);
        self::assertSame('jwt-secret-token', $sandboxToken->accessToken);

        $records = $recorder->getRecords();
        self::assertCount(2, $records);
        self::assertTrue($records[0]->successful);
        self::assertSame('[REDACTED]', $records[0]->requestSummary['refresh_token'] ?? null);
        self::assertSame('[REDACTED]', $records[0]->responseSummary['access_token'] ?? null);
        self::assertSame('[REDACTED]', $records[1]->requestSummary['password'] ?? null);
        self::assertSame(59, $records[0]->rateLimit?->remaining);
    }

    public function testParsesRfc9457ProblemAndHandlesNonJson502WithTelemetry(): void
    {
        $mockHttp = new MockHttpClient([
            new MockResponse(json_encode([
                'type' => 'urn:problem-type:identity:rate-limited',
                'title' => 'İstek limiti aşıldı',
                'status' => 429,
                'detail' => 'Çok fazla istek gönderildi.',
                'instance' => '/auth/v3/token/refresh',
                'code' => 'rate_limited',
                'error' => 'temporarily_unavailable',
                'retry_after' => 42,
                'request_id' => 'req-429-id',
            ], JSON_THROW_ON_ERROR), [
                'http_code' => 429,
                'response_headers' => [
                    'content-type' => 'application/problem+json',
                    'retry-after' => '42',
                ],
            ]),
            new MockResponse('<html>503 Service Unavailable</html>', [
                'http_code' => 503,
                'response_headers' => ['retry-after' => '10'],
            ]),
            new MockResponse(json_encode([
                'code' => 'invalid_refresh_token',
                'title' => 'Invalid token rotated-secret-token-99',
                'detail' => 'Rejected rotated-secret-token-99 and primary-api-key-11',
                'error_description' => 'Token rotated-secret-token-99 expired',
            ], JSON_THROW_ON_ERROR), ['http_code' => 401]),
        ]);

        $recorder = new InMemoryRequestRecorder(enabled: true);
        $client = new AuthClient($mockHttp, null, $recorder);
        $account = new AccountConfig(name: 'prod', sandbox: false, apiKey: 'primary-api-key-11');

        try {
            $client->refreshToken($account, 'invalid');
            self::fail('Expected AuthenticationException to be thrown.');
        } catch (AuthenticationException $e) {
            self::assertSame(429, $e->httpStatus);
            self::assertSame(AuthErrorCode::RATE_LIMITED, $e->errorCode);
            self::assertSame('req-429-id', $e->requestId);
            self::assertSame(42, $e->retryAfter);
            self::assertTrue($e->isRetryable());
            self::assertFalse($e->isInvalidRefreshToken());
        }

        // Non-JSON 503 must still produce AuthenticationException (retryable) AND record telemetry
        try {
            $client->refreshToken($account, 'invalid');
            self::fail('Expected AuthenticationException on 503 HTML.');
        } catch (AuthenticationException $e) {
            self::assertSame(503, $e->httpStatus);
            self::assertTrue($e->isRetryable());
            self::assertSame(10, $e->retryAfter);
        }

        self::assertCount(2, $recorder->getRecords());
        self::assertSame(503, $recorder->getRecords()[1]->statusCode);

        // Reflected rotated refresh_token & account apiKey in JSON 401 body must be scrubbed from exception & profiler
        try {
            $client->refreshToken($account, 'rotated-secret-token-99');
            self::fail('Expected AuthenticationException on 401.');
        } catch (AuthenticationException $e) {
            self::assertStringNotContainsString('rotated-secret-token-99', $e->getMessage());
            self::assertStringNotContainsString('primary-api-key-11', $e->getMessage());
            self::assertStringNotContainsString('rotated-secret-token-99', (string) $e->detail);
            self::assertStringNotContainsString('rotated-secret-token-99', (string) $e->oauthErrorDescription);
        }
        $reflectedSummary = $recorder->getRecords()[2]->responseSummary;
        self::assertStringNotContainsString('rotated-secret-token-99', (string) ($reflectedSummary['detail'] ?? ''));
        self::assertStringNotContainsString('primary-api-key-11', (string) ($reflectedSummary['detail'] ?? ''));
    }
}
