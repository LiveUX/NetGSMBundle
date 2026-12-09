<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\Iys;

use DateTimeImmutable;
use DateTimeZone;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\ValidationException;
use LiveUX\NetgsmBundle\Http\InMemoryRequestRecorder;
use LiveUX\NetgsmBundle\Http\IysHttpClient;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentSource;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentStatus;
use LiveUX\NetgsmBundle\Iys\Enum\ConsentType;
use LiveUX\NetgsmBundle\Iys\Enum\IysPath;
use LiveUX\NetgsmBundle\Iys\Enum\RecipientType;
use LiveUX\NetgsmBundle\Iys\IysClient;
use LiveUX\NetgsmBundle\Iys\Request\ConsentQueryItem;
use LiveUX\NetgsmBundle\Iys\Request\ConsentRecord;
use LiveUX\NetgsmBundle\Iys\Request\SaveConsentsRequest;
use LiveUX\NetgsmBundle\Iys\Request\SearchConsentsRequest;
use LiveUX\NetgsmBundle\Iys\Response\SearchConsentsResponse;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class IysClientTest extends TestCase
{
    public function testSearchSaveAndWebhookWorkEndToEnd(): void
    {
        $capturedUrls = [];
        $capturedSaveBody = '';
        $mockHttp = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedUrls, &$capturedSaveBody): MockResponse {
            $capturedUrls[] = $method . ' ' . $url;

            if ($method === 'GET' && str_contains($url, '/consents')) {
                return new MockResponse(json_encode([
                    'success' => true,
                    'errorCode' => 0,
                    'message' => 'success',
                    'data' => [
                        [
                            'type' => 'MESAJ',
                            'source' => 'HS_WEB',
                            'recipient' => '+905321234567',
                            'status' => 'ONAY',
                            'consentDate' => '2026-01-01 10:00:00',
                            'recipientType' => 'BIREYSEL',
                            'errorCode' => 0,
                            'message' => null,
                        ],
                        [
                            'type' => 'EPOSTA',
                            'source' => null,
                            'recipient' => 'ornek@mail.com',
                            'status' => null,
                            'consentDate' => null,
                            'recipientType' => 'BIREYSEL',
                            'errorCode' => 81,
                            'message' => 'Resource not found',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['x-thread-id' => 'iys-trace-1']]);
            }

            if ($method === 'POST' && str_contains($url, '/consents')) {
                $capturedSaveBody = (string) ($options['body'] ?? '');

                return new MockResponse(json_encode([
                    'success' => true,
                    'errorCode' => 0,
                    'message' => 'success',
                    'data' => [
                        'uid' => 'uid-save-1',
                        'erroritem' => [
                            ['index' => 1, 'field' => 'recipient', 'message' => 'Invalid phone'],
                        ],
                    ],
                ], JSON_THROW_ON_ERROR), ['http_code' => 200]);
            }

            return new MockResponse(json_encode([
                'success' => true,
                'errorCode' => 0,
                'message' => 'success',
                'data' => ['uid' => 'uid-webhook-1'],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200]);
        });

        $requestedScopes = [];
        $tokenManager = new class($requestedScopes) implements TokenManagerInterface {
            /** @var list<?string> */
            public array $scopes;

            /** @param list<?string> $scopes */
            public function __construct(array &$scopes)
            {
                $this->scopes = &$scopes;
            }

            public function getAccessToken(AccountConfig $account, ?string $scope = null): string
            {
                $this->scopes[] = $scope;

                return 'bearer-jwt';
            }

            public function refreshAfterUnauthorized(AccountConfig $account, string $rejectedAccessToken, ?string $scope = null): string
            {
                return 'fresh-jwt';
            }

            public function invalidate(AccountConfig $account, ?string $scope = null): void
            {
            }
        };

        $account = new AccountConfig(name: 'prod', apiKey: 'api-key', iysBrandCode: 123456);
        $client = new IysClient($account, new IysHttpClient($mockHttp, $tokenManager));

        // Non-0-indexed single item works safely without Undefined array key 0
        $single = $client->searchConsents(new SearchConsentsRequest(
            items: [3 => new ConsentQueryItem('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ)],
            requestId: 'req-trace-123456',
        ));
        self::assertCount(2, $single->consents);
        self::assertSame('iys', $requestedScopes[0]);

        // Bulk search encodes deepObject data[0][recipient]=...
        $searchRes = $client->searchConsents(new SearchConsentsRequest(
            items: [
                new ConsentQueryItem('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ),
                new ConsentQueryItem('ornek@mail.com', RecipientType::BIREYSEL, ConsentType::EPOSTA),
            ],
            path: IysPath::SMSAPI,
        ));

        self::assertCount(2, $searchRes->consents);
        self::assertTrue($searchRes->consents[0]->isApproved());
        self::assertFalse($searchRes->consents[1]->isFound());
        self::assertCount(2, $capturedUrls);
        $bulkSearchUrl = array_slice($capturedUrls, -1)[0];
        self::assertStringContainsString('brandCode=123456', $bulkSearchUrl);
        self::assertStringContainsString('data%5B0%5D%5Brecipient%5D=%2B905321234567', $bulkSearchUrl);

        // Save consents converts UTC date to Europe/Istanbul (+3h -> 19:46:00)
        $saveRes = $client->saveConsents(new SaveConsentsRequest([
            new ConsentRecord(
                recipient: '+905321234567',
                recipientType: RecipientType::BIREYSEL,
                type: ConsentType::MESAJ,
                source: ConsentSource::HS_WEB,
                status: ConsentStatus::ONAY,
                consentDate: new DateTimeImmutable('2026-02-20 16:46:00', new DateTimeZone('UTC')),
            ),
        ]));

        self::assertSame('uid-save-1', $saveRes->uid);
        self::assertTrue($saveRes->hasRejections());
        self::assertStringContainsString('2026-02-20 19:46:00', $capturedSaveBody);

        // Webhook save with requestId
        $hookRes = $client->saveWebhook('https://example.com/iys-hook', requestId: 'req-hook-1234');
        self::assertSame('uid-webhook-1', $hookRes->uid);
    }

    public function testMapsIysErrorsBlocksSandboxAndValidatesRequestId(): void
    {
        $mockHttp = new MockHttpClient([
            new MockResponse(json_encode([
                'success' => false,
                'errorCode' => '70',
                'message' => 'Validation failed',
                'data' => ['errors' => ['brandCode' => 'The brand code field is required.']],
            ], JSON_THROW_ON_ERROR), ['http_code' => 422, 'response_headers' => ['x-thread-id' => 'thr-70']]),
            new MockResponse(json_encode([
                'success' => false,
                'errorCode' => 51,
                'message' => 'Token invalid',
            ], JSON_THROW_ON_ERROR), ['http_code' => 401]),
        ]);

        $tokenManager = $this->createStub(TokenManagerInterface::class);
        $tokenManager->method('getAccessToken')->willReturn('jwt');

        $client = new IysClient(new AccountConfig(name: 'prod', accessToken: 'static-jwt', iysBrandCode: 1), new IysHttpClient($mockHttp, $tokenManager));

        try {
            $client->searchConsent('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ);
            self::fail('Expected ValidationException');
        } catch (ValidationException $e) {
            self::assertSame('70', $e->rawErrorCode);
            self::assertSame('thr-70', $e->requestId);
            self::assertCount(1, $e->violations);
            self::assertSame('brandCode', $e->violations[0]->field);
        }

        // Static token 401 -> AuthenticationException
        $caughtAuth = false;
        try {
            $client->searchConsent('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ);
        } catch (AuthenticationException) {
            $caughtAuth = true;
        }
        self::assertTrue($caughtAuth);

        // Invalid X-Request-Id format rejected before network call
        $caughtReqId = false;
        try {
            $client->searchConsent('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ, requestId: 'bad');
        } catch (ConfigurationException) {
            $caughtReqId = true;
        }
        self::assertTrue($caughtReqId);

        // Sandbox account blocked without iys_base_url override
        $sandboxClient = new IysClient(new AccountConfig(name: 'sb', sandbox: true, username: '850', password: 'pw', iysBrandCode: 1), new IysHttpClient(new MockHttpClient(), $tokenManager));
        $this->expectException(ConfigurationException::class);
        $sandboxClient->searchConsent('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ);
    }

    public function testIysRetriesOnceOn401CollapsesBulkQueryPiiAndParsesSingleObjectData(): void
    {
        $attempts = 0;
        $mockHttp = new MockHttpClient(static function () use (&$attempts): MockResponse {
            ++$attempts;
            if ($attempts === 1) {
                return new MockResponse(json_encode(['success' => false, 'errorCode' => 51, 'message' => 'Expired'], JSON_THROW_ON_ERROR), ['http_code' => 401]);
            }

            return new MockResponse(json_encode([
                'success' => true,
                'errorCode' => 0,
                'message' => 'success',
                'data' => [
                    'recipient' => '+905321234567',
                    'recipientType' => 'BIREYSEL',
                    'type' => 'MESAJ',
                    'status' => 'ONAY',
                    'source' => 'HS_WEB',
                    'consentDate' => '2026-01-01 10:00:00',
                    'errorCode' => 0,
                ],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200]);
        });

        $refreshed = 0;
        $tokenManager = new class($refreshed) implements TokenManagerInterface {
            public function __construct(public int &$refreshed)
            {
            }

            public function getAccessToken(AccountConfig $account, ?string $scope = null): string
            {
                return 'stale-iys-jwt';
            }

            public function refreshAfterUnauthorized(AccountConfig $account, string $rejectedAccessToken, ?string $scope = null): string
            {
                ++$this->refreshed;

                return 'fresh-iys-jwt';
            }

            public function invalidate(AccountConfig $account, ?string $scope = null): void
            {
            }
        };

        $recorder = new InMemoryRequestRecorder(enabled: true);
        $client = new IysClient(new AccountConfig(name: 'prod', apiKey: 'key', iysBrandCode: 1), new IysHttpClient($mockHttp, $tokenManager, $recorder));
        $res = $client->searchConsents(new SearchConsentsRequest([
            new ConsentQueryItem('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ),
            new ConsentQueryItem('pii@example.com', RecipientType::BIREYSEL, ConsentType::EPOSTA),
        ]));

        self::assertSame(1, $refreshed);
        self::assertSame(2, $attempts);
        self::assertCount(1, $res->consents);
        self::assertTrue($res->consents[0]->isApproved());
        self::assertSame('[2 items]', $recorder->getRecords()[1]->requestSummary['query']['data'] ?? null);

        // Direct single-object hydration check (including not-found record without recipient/status)
        $single = SearchConsentsResponse::fromArray(['success' => 'false', 'errorCode' => '0', 'data' => ['recipient' => '+905321234567', 'status' => 'ONAY', 'errorCode' => '0']]);
        self::assertFalse($single->success);
        self::assertCount(1, $single->consents);

        $singleNotFound = SearchConsentsResponse::fromArray(['success' => true, 'errorCode' => 0, 'data' => ['errorCode' => 81, 'queryStatus' => 'NOT_FOUND', 'message' => 'Not found']]);
        self::assertCount(1, $singleNotFound->consents);
        self::assertFalse($singleNotFound->consents[0]->isFound());

        // HTTP 200 IYS errorCode 150 throws retryable RateLimitException; 401 retry scrubs BOTH stale & fresh JWTs from exception & profiler
        $rateHttp = new MockHttpClient([
            new MockResponse(json_encode(['success' => false, 'errorCode' => 150, 'message' => 'Too many requests'], JSON_THROW_ON_ERROR), ['http_code' => 200]),
            new MockResponse(json_encode(['success' => false, 'errorCode' => 51, 'message' => 'Expired'], JSON_THROW_ON_ERROR), ['http_code' => 401]),
            new MockResponse(json_encode(['success' => false, 'errorCode' => 99, 'message' => 'Old stale-iys-jwt revoked and fresh-iys-jwt failed'], JSON_THROW_ON_ERROR), ['http_code' => 500]),
        ]);
        $iysJwtRecorder = new InMemoryRequestRecorder(enabled: true);
        $rateClient = new IysClient(new AccountConfig(name: 'prod', apiKey: 'key', iysBrandCode: 1), new IysHttpClient($rateHttp, $tokenManager, $iysJwtRecorder));
        $caughtRetryableRate = false;
        try {
            $rateClient->searchConsent('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ);
        } catch (RateLimitException $e) {
            $caughtRetryableRate = $e->isRetryable();
        }
        self::assertTrue($caughtRetryableRate);

        try {
            $rateClient->searchConsent('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ);
            self::fail('Expected ApiException on IYS 500');
        } catch (ApiException $e) {
            self::assertStringNotContainsString('stale-iys-jwt', $e->getMessage());
            self::assertStringNotContainsString('fresh-iys-jwt', $e->getMessage());
            self::assertStringNotContainsString('stale-iys-jwt', (string) ($iysJwtRecorder->getRecords()[2]->responseSummary['message'] ?? ''));
            self::assertStringNotContainsString('fresh-iys-jwt', (string) ($iysJwtRecorder->getRecords()[2]->responseSummary['message'] ?? ''));
        }

        // ConsentRecord canonicalizes single-digit / tab-separated valid date strings to Y-m-d H:i:s; documented retailer value 0 is accepted
        $canonicalConsent = new ConsentRecord('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ, ConsentSource::HS_WEB, ConsentStatus::ONAY, "2026-2-5\t9:05:00", retailerCode: 0, retailerAccess: [0, 1]);
        self::assertSame('2026-02-05 09:05:00', $canonicalConsent->toArray()['consentDate']);
        self::assertSame(0, $canonicalConsent->toArray()['retailerCode']);
        self::assertSame([0, 1], $canonicalConsent->toArray()['retailerAccess']);

        // ConsentRecord rejects empty/non-positive retailerAccess and malformed string consentDate
        foreach ([
            static fn (): ConsentRecord => new ConsentRecord('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ, ConsentSource::HS_WEB, ConsentStatus::ONAY, '2026-01-01 10:00:00', retailerAccess: []),
            static fn (): ConsentRecord => new ConsentRecord('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ, ConsentSource::HS_WEB, ConsentStatus::ONAY, '2026-01-01 10:00:00', retailerAccess: [-1]),
            static fn (): ConsentRecord => new ConsentRecord('+905321234567', RecipientType::BIREYSEL, ConsentType::MESAJ, ConsentSource::HS_WEB, ConsentStatus::ONAY, 'not-a-date'),
        ] as $invalid) {
            $caught = false;
            try {
                $invalid();
            } catch (ConfigurationException) {
                $caught = true;
            }
            self::assertTrue($caught);
        }
    }
}
