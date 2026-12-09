<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\Config;

use Closure;
use DateTimeImmutable;
use LiveUX\NetgsmBundle\Auth\TokenManagerInterface;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Config\AccountConfigProviderInterface;
use LiveUX\NetgsmBundle\Config\NetgsmConfig;
use LiveUX\NetgsmBundle\DataCollector\NetgsmDataCollector;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Http\InMemoryRequestRecorder;
use LiveUX\NetgsmBundle\Http\IysHttpClientInterface;
use LiveUX\NetgsmBundle\Http\LegacyHttpClientInterface;
use LiveUX\NetgsmBundle\Http\NetgsmHttpClientInterface;
use LiveUX\NetgsmBundle\Http\RecordedRequest;
use LiveUX\NetgsmBundle\Http\WhatsAppHttpClientInterface;
use LiveUX\NetgsmBundle\NetgsmManager;
use LiveUX\NetgsmBundle\Proxy\DefaultSmsClient;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class DynamicAccountConfigTest extends TestCase
{
    public function testNetgsmManagerAndDefaultProxyReactImmediatelyToDynamicProviderChanges(): void
    {
        $initial = new AccountConfig(
            name: 'default',
            sandbox: false,
            apiKey: '11111111-1111-1111-1111-111111111111',
            defaultSender: 'OLDBRAND',
            defaultEncoding: SmsEncoding::DEFAULT,
        );

        $provider = new class($initial) implements AccountConfigProviderInterface {
            public function __construct(public AccountConfig $current)
            {
            }

            public function getAccount(?string $name = null): AccountConfig
            {
                if ($name !== null && $name !== '' && $name !== $this->current->name) {
                    throw new ConfigurationException(sprintf('Unknown account "%s".', $name));
                }

                return $this->current;
            }

            public function hasAccount(string $name): bool
            {
                return $name === $this->current->name;
            }

            public function getDefaultAccountName(): string
            {
                return $this->current->name;
            }

            public function getAccountNames(): array
            {
                return [$this->current->name];
            }
        };

        $captured = [];
        $httpClient = $this->createCapturingSmsHttpClient($captured);
        $tokenManager = $this->createStub(TokenManagerInterface::class);

        $manager = new NetgsmManager($provider, $httpClient, $tokenManager);
        $defaultProxy = new DefaultSmsClient($manager);

        $firstClient = $manager->sms();
        $sameClient = $manager->sms();
        self::assertSame($firstClient, $sameClient);

        $defaultProxy->getBalance();
        self::assertCount(1, $captured);
        self::assertSame('OLDBRAND', $captured[0]->defaultSender);
        self::assertSame('11111111-1111-1111-1111-111111111111', $captured[0]->apiKey);

        // Simulate an Admin Panel save updating API key, sender, and encoding in DB
        $provider->current = new AccountConfig(
            name: 'default',
            sandbox: false,
            apiKey: '22222222-2222-2222-2222-222222222222',
            defaultSender: 'NEWBRAND',
            defaultEncoding: SmsEncoding::TURKISH,
        );

        $updatedClient = $manager->sms();
        self::assertNotSame($firstClient, $updatedClient);

        // The same autowired DefaultSmsClient proxy reflects the DB change immediately without worker restart!
        $defaultProxy->getBalance();
        self::assertCount(2, $captured);
        self::assertSame('NEWBRAND', $captured[1]->defaultSender);
        self::assertSame('22222222-2222-2222-2222-222222222222', $captured[1]->apiKey);
        self::assertSame(SmsEncoding::TURKISH, $captured[1]->defaultEncoding);
    }

    public function testAdHocAccountConfigAndEmptyDbProxyInstantiation(): void
    {
        $emptyProvider = new class implements AccountConfigProviderInterface {
            public function getAccount(?string $name = null): AccountConfig
            {
                throw new ConfigurationException('No static accounts configured.');
            }

            public function hasAccount(string $name): bool
            {
                return false;
            }

            public function getDefaultAccountName(): string
            {
                return 'default';
            }

            public function getAccountNames(): array
            {
                return [];
            }
        };

        $captured = [];
        $smsHttp = $this->createCapturingSmsHttpClient($captured);
        $iysHttp = $this->createStub(IysHttpClientInterface::class);
        $whatsappHttp = $this->createStub(WhatsAppHttpClientInterface::class);
        $legacyHttp = $this->createStub(LegacyHttpClientInterface::class);
        $tokenManager = $this->createMock(TokenManagerInterface::class);

        $adHoc = new AccountConfig(
            name: 'admin_test',
            sandbox: true,
            username: '8500000000',
            password: 'password001',
            defaultSender: 'TESTHEADER',
            iysBrandCode: 123456,
            whatsappFrom: '908500000000',
        );

        // invalidateToken invalidates both primary scope and distinct iysScope
        $tokenManager->expects(self::exactly(2))
            ->method('invalidate');

        $manager = new NetgsmManager(
            config: $emptyProvider,
            httpClient: $smsHttp,
            tokenManager: $tokenManager,
            iysHttpClient: $iysHttp,
            whatsAppHttpClient: $whatsappHttp,
            legacyHttpClient: $legacyHttp,
        );

        // Instantiating DefaultSmsClient on an empty DB must NOT crash eagerly!
        $proxy = new DefaultSmsClient($manager);
        self::assertInstanceOf(DefaultSmsClient::class, $proxy);

        $smsClient = $manager->sms($adHoc);
        $smsClient->getBalance();
        self::assertCount(1, $captured);
        self::assertSame('admin_test', $captured[0]->name);
        self::assertTrue($captured[0]->sandbox);

        self::assertSame($manager->iys($adHoc), $manager->iys($adHoc));
        self::assertSame($manager->whatsapp($adHoc), $manager->whatsapp($adHoc));
        self::assertSame($manager->voiceMessage($adHoc), $manager->voiceMessage($adHoc));
        self::assertSame($manager->fax($adHoc), $manager->fax($adHoc));
        self::assertSame($manager->landline($adHoc), $manager->landline($adHoc));

        $manager->invalidateToken($adHoc);
        self::assertNotSame($smsClient, $manager->sms($adHoc));

        $afterInvalidate = $manager->sms($adHoc);
        $manager->reset();
        self::assertNotSame($afterInvalidate, $manager->sms($adHoc));
    }

    public function testAccountConfigConstructorNormalizesEmptyStringsAndCacheFingerprintChanges(): void
    {
        $blank = new AccountConfig(name: '  ', apiKey: '   ', username: '', password: '', authBaseUrl: 'https://example.com/auth/v3/');
        self::assertSame('default', $blank->name);
        self::assertFalse($blank->hasApiKey());
        self::assertFalse($blank->hasCredentials());
        self::assertFalse($blank->hasAnyAuthentication());
        self::assertSame('https://example.com/auth/v3', $blank->getEffectiveAuthBaseUrl());

        $base = new AccountConfig(
            name: 'default',
            sandbox: false,
            apiKey: 'key-1',
            username: '8500000000',
            password: 'secret-1',
            accessToken: 'tok-1',
            scope: 'sms',
        );

        $changedPassword = new AccountConfig(name: 'default', sandbox: false, apiKey: 'key-1', username: '8500000000', password: 'secret-2', accessToken: 'tok-1', scope: 'sms');
        $changedToken = new AccountConfig(name: 'default', sandbox: false, apiKey: 'key-1', username: '8500000000', password: 'secret-1', accessToken: 'tok-2', scope: 'sms');
        $changedSandbox = new AccountConfig(name: 'default', sandbox: true, apiKey: 'key-1', username: '8500000000', password: 'secret-1', accessToken: 'tok-1', scope: 'sms');

        self::assertNotSame($base->getCacheFingerprint(), $changedPassword->getCacheFingerprint());
        self::assertNotSame($base->getCacheFingerprint(), $changedToken->getCacheFingerprint());
        self::assertNotSame($base->getCacheFingerprint(), $changedSandbox->getCacheFingerprint());
        // Shared live api_key uses refresh_token grant (no scope param), so SMS & IYS share one fingerprint/lock
        self::assertSame($base->getCacheFingerprint('sms'), $base->getCacheFingerprint('iys'));
        // Dedicated iys_api_key or Sandbox password grant isolates SMS vs IYS fingerprints
        $dedicatedIys = new AccountConfig(name: 'default', sandbox: false, apiKey: 'key-1', iysApiKey: 'key-iys');
        self::assertNotSame($dedicatedIys->getCacheFingerprint('sms'), $dedicatedIys->getCacheFingerprint('iys'));
        self::assertNotSame($changedSandbox->getCacheFingerprint('sms'), $changedSandbox->getCacheFingerprint('iys'));

        // Unquoted YAML integer values for subscriber usernames, numeric senders, passwords, WhatsApp numbers, partner codes hydrate cleanly as strings
        $numericYaml = AccountConfig::fromArray('numeric_yaml', [
            'username' => 8503001234,
            'password' => 12345678,
            'default_sender' => 8503001234,
            'whatsapp_from' => 908503001234,
            'partner_code' => 98765,
            'app_name' => 1001,
            'api_key' => true, // booleans must still be rejected as null
        ]);
        self::assertSame('8503001234', $numericYaml->username);
        self::assertSame('12345678', $numericYaml->password);
        self::assertSame('8503001234', $numericYaml->defaultSender);
        self::assertSame('908503001234', $numericYaml->whatsappFrom);
        self::assertSame('98765', $numericYaml->partnerCode);
        self::assertSame('1001', $numericYaml->appName);
        self::assertNull($numericYaml->apiKey);
    }

    public function testDataCollectorSkipsDbQueriesWhenUnusedAndResolvesReferencedAccountsSafely(): void
    {
        $queryCount = 0;
        $dynamicProvider = new class($queryCount) implements AccountConfigProviderInterface {
            public function __construct(public int &$queryCount)
            {
            }

            public function getAccount(?string $name = null): AccountConfig
            {
                ++$this->queryCount;

                return new AccountConfig(
                    name: 'db_account',
                    sandbox: false,
                    apiKey: 'db-api-key',
                    defaultSender: 'DBSENDER',
                );
            }

            public function hasAccount(string $name): bool
            {
                return $name === 'db_account';
            }

            public function getDefaultAccountName(): string
            {
                return 'db_account';
            }

            public function getAccountNames(): array
            {
                return ['db_account'];
            }
        };

        // 0 requests recorded -> 0 DB queries on unrelated dev pages!
        $emptyRecorder = new InMemoryRequestRecorder(enabled: true);
        $idleCollector = new NetgsmDataCollector($emptyRecorder, $dynamicProvider);
        $idleCollector->collect(new Request(), new Response());
        self::assertTrue($idleCollector->isDynamicProvider());
        self::assertSame(0, $queryCount);
        self::assertSame([], $idleCollector->getAccounts());

        // When a request ran for db_account, collector resolves it cleanly
        $activeRecorder = new InMemoryRequestRecorder(enabled: true);
        $activeRecorder->record(new RecordedRequest('db_account', false, 'sms', 'GET', '/balance', 200, 12.5, new DateTimeImmutable(), true));
        $activeCollector = new NetgsmDataCollector($activeRecorder, $dynamicProvider);
        $activeCollector->collect(new Request(), new Response());

        $accounts = $activeCollector->getAccounts();
        self::assertCount(1, $accounts);
        self::assertSame(1, $queryCount);
        self::assertSame('db_account', $accounts[0]['name']);
        self::assertSame('api_key', $accounts[0]['authMode']);
        self::assertSame('DBSENDER', $accounts[0]['defaultSender']);
        self::assertTrue($accounts[0]['isDefault']);

        // Never crashes even if provider throws
        $failingProvider = new class implements AccountConfigProviderInterface {
            public function getAccount(?string $name = null): AccountConfig
            {
                throw new RuntimeException('Database unavailable');
            }

            public function hasAccount(string $name): bool
            {
                throw new RuntimeException('Database unavailable');
            }

            public function getDefaultAccountName(): string
            {
                throw new RuntimeException('Database unavailable');
            }

            public function getAccountNames(): array
            {
                throw new RuntimeException('Database unavailable');
            }
        };

        $resilientCollector = new NetgsmDataCollector($activeRecorder, $failingProvider);
        $resilientCollector->collect(new Request(), new Response());

        self::assertSame([], $resilientCollector->getAccounts());

        // NetgsmDataCollector::reset() also resets the underlying InMemoryRequestRecorder
        self::assertSame(1, $activeRecorder->getTotalRequestCount());
        $resilientCollector->reset();
        self::assertSame(0, $activeRecorder->getTotalRequestCount());
    }

    public function testNumericAccountNamesAndIysApiKeyAuthModeInConfigAndCollector(): void
    {
        $config = NetgsmConfig::fromArray([
            'accounts' => [
                '8503000000' => [
                    'iys_api_key' => 'iys-only-uuid',
                    'default_sender' => 'NUMERIC',
                ],
            ],
        ]);

        self::assertSame('8503000000', $config->getDefaultAccountName());
        self::assertSame(['8503000000'], $config->getAccountNames());
        self::assertTrue($config->hasAccount('8503000000'));
        self::assertSame('iys-only-uuid', $config->getAccount('8503000000')->iysApiKey);

        $collector = new NetgsmDataCollector(new InMemoryRequestRecorder(enabled: true), $config, $config);
        $collector->collect(new Request(), new Response());

        $accounts = $collector->getAccounts();
        self::assertCount(1, $accounts);
        self::assertSame('8503000000', $accounts[0]['name']);
        self::assertSame('iys_api_key', $accounts[0]['authMode']);
        self::assertTrue($accounts[0]['isDefault']);

        // String 'false' booleans in fromArray() must evaluate to false (never (bool) 'false' === true)
        $stringBoolConfig = NetgsmConfig::fromArray([
            'profiler' => ['enabled' => 'false'],
            'webhooks' => [
                'enabled' => 'false',
                'allow_unauthenticated' => 'false',
            ],
            'accounts' => [
                'safe' => [
                    'sandbox' => 'false',
                    'enterprise_otp' => 'false',
                ],
            ],
        ]);
        self::assertFalse($stringBoolConfig->profilerEnabled);
        self::assertFalse($stringBoolConfig->webhooksEnabled);
        self::assertFalse($stringBoolConfig->allowUnauthenticatedWebhooks);
        self::assertFalse($stringBoolConfig->getAccount('safe')->sandbox);
        self::assertFalse($stringBoolConfig->getAccount('safe')->enterpriseOtp);

        // Password preserves meaningful leading/trailing spaces
        $spacedPass = new AccountConfig(name: 'sp', username: '850', password: ' pass ');
        self::assertSame(' pass ', $spacedPass->password);

        // Non-finite timeout, invalid base URLs, and invalid fromArray types throw ConfigurationException
        foreach ([
            static fn (): AccountConfig => new AccountConfig(name: 'inf', timeout: \INF),
            static fn (): AccountConfig => new AccountConfig(name: 'slash', sandbox: true, authBaseUrl: '/'),
            static fn (): AccountConfig => new AccountConfig(name: 'ftp', smsBaseUrl: 'ftp://example.com'),
            static fn (): AccountConfig => new AccountConfig(name: 'cred', iysBaseUrl: 'https://user:pass@example.com/iys'),
            static fn (): AccountConfig => AccountConfig::fromArray('bad_timeout', ['timeout' => 'abc']),
            static fn (): AccountConfig => AccountConfig::fromArray('bad_enc', ['default_encoding' => ['nested']]),
        ] as $factory) {
            $caught = false;
            try {
                $factory();
            } catch (ConfigurationException) {
                $caught = true;
            }
            self::assertTrue($caught);
        }
    }

    /**
     * @param list<AccountConfig> $captured
     */
    private function createCapturingSmsHttpClient(array &$captured): NetgsmHttpClientInterface
    {
        $recordAccount = static function (AccountConfig $account) use (&$captured): void {
            $captured[] = $account;
        };

        return new class($recordAccount) implements NetgsmHttpClientInterface {
            /**
             * @param Closure(AccountConfig): void $recordAccount
             */
            public function __construct(private readonly Closure $recordAccount)
            {
            }

            public function request(AccountConfig $account, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): array
            {
                ($this->recordAccount)($account);

                return [
                    'balance' => [
                        ['amount' => 100, 'balance_name' => 'Adet SMS'],
                    ],
                ];
            }
        };
    }
}
