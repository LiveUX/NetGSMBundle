<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\Auth;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Auth\AuthClientInterface;
use LiveUX\NetgsmBundle\Auth\Token;
use LiveUX\NetgsmBundle\Auth\TokenManager;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\AuthErrorCode;
use LiveUX\NetgsmBundle\Event\TokenRefreshedEvent;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class TokenManagerTest extends TestCase
{
    public function testCachesRotatesAndCoordinatesTokensAcrossWorkers(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-10-01T12:00:00+03:00'));
        $cache = new ArrayAdapter();
        $lockFactory = new LockFactory(new InMemoryStore());
        $dispatcher = new EventDispatcher();

        $events = [];
        $dispatcher->addListener(TokenRefreshedEvent::class, static function (TokenRefreshedEvent $event) use (&$events): void {
            $events[] = $event;
        });

        $refreshCalls = [];
        $authClient = new class($clock, $refreshCalls) implements AuthClientInterface {
            /** @var list<string> */
            public array $calls;

            /**
             * @param list<string> $calls
             */
            public function __construct(
                private readonly MockClock $clock,
                array &$calls,
            ) {
                $this->calls = &$calls;
            }

            public function refreshToken(AccountConfig $account, string $refreshToken): Token
            {
                $this->calls[] = $refreshToken;
                $n = count($this->calls);

                return new Token(
                    accessToken: 'access-v' . $n,
                    tokenType: 'Bearer',
                    expiresIn: 3600,
                    expiresAt: $this->clock->now()->modify('+3600 seconds'),
                    refreshToken: 'rotated-refresh-v' . $n,
                    scope: 'sms',
                    userId: 100001,
                    subUserId: 2,
                );
            }

            public function issueToken(AccountConfig $account, string $username, string $password, string $scope = 'sms'): Token
            {
                TestCase::fail('issueToken should not be called when api_key is configured.');
            }
        };

        $managerA = new TokenManager($authClient, $cache, $lockFactory, $clock, $dispatcher);
        $managerB = new TokenManager($authClient, $cache, $lockFactory, $clock, $dispatcher);
        $account = new AccountConfig(name: 'default', apiKey: 'initial-api-key', tokenLeeway: 300);

        self::assertSame('access-v1', $managerA->getAccessToken($account));
        self::assertSame('access-v1', $managerB->getAccessToken($account));
        self::assertSame(['initial-api-key'], $refreshCalls);
        self::assertCount(1, $events);

        $clock->sleep(3400);
        self::assertSame('access-v2', $managerA->getAccessToken($account));
        self::assertSame(['initial-api-key', 'rotated-refresh-v1'], $refreshCalls);

        self::assertSame('access-v2', $managerB->refreshAfterUnauthorized($account, 'access-v1'));
        self::assertCount(2, $refreshCalls);

        self::assertSame('access-v3', $managerB->refreshAfterUnauthorized($account, 'access-v2'));
        self::assertSame(['initial-api-key', 'rotated-refresh-v1', 'rotated-refresh-v2'], $refreshCalls);

        // Reset clears worker-local memory cache without losing PSR-6 shared cache
        $managerA->reset();
        self::assertSame('access-v3', $managerA->getAccessToken($account));
        self::assertCount(3, $refreshCalls);
    }

    public function testFallsBackToPasswordGrantWhenRotatedSandboxRefreshTokenExpires(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-10-01T12:00:00+03:00'));
        $cache = new ArrayAdapter();

        $issueCount = 0;
        $authClient = new class($clock, $issueCount) implements AuthClientInterface {
            public function __construct(
                private readonly MockClock $clock,
                public int &$issueCount,
            ) {
            }

            public function refreshToken(AccountConfig $account, string $refreshToken): Token
            {
                throw new AuthenticationException('Expired refresh token', 401, AuthErrorCode::INVALID_REFRESH_TOKEN, 'invalid_refresh_token');
            }

            public function issueToken(AccountConfig $account, string $username, string $password, string $scope = 'sms'): Token
            {
                ++$this->issueCount;

                return new Token(
                    accessToken: 'sandbox-jwt-' . $this->issueCount,
                    tokenType: 'Bearer',
                    expiresIn: 600,
                    expiresAt: $this->clock->now()->modify('+600 seconds'),
                    refreshToken: 'sandbox-refresh-' . $this->issueCount,
                    scope: $scope,
                    userId: 900001,
                    subUserId: 0,
                );
            }
        };

        $manager = new TokenManager($authClient, $cache, null, $clock);
        // Even if a leftover live apiKey exists on a sandbox account, sandbox prefers password grant cleanly
        $sandboxAccount = new AccountConfig(
            name: 'sandbox',
            sandbox: true,
            apiKey: 'leftover-live-key',
            username: '8500000000',
            password: 'password001',
            tokenLeeway: 60,
        );

        self::assertSame('sandbox-jwt-1', $manager->getAccessToken($sandboxAccount));
        $clock->sleep(560);
        self::assertSame('sandbox-jwt-2', $manager->getAccessToken($sandboxAccount));
        self::assertSame(2, $issueCount);
    }

    public function testStaticAccessTokenPrecedenceLivePasswordGuardLeewayClampAndIysScope(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-10-01T12:00:00+03:00'));
        $refreshKeys = [];
        $authClient = new class($clock, $refreshKeys) implements AuthClientInterface {
            /** @var list<string> */
            public array $keys;

            /** @param list<string> $keys */
            public function __construct(private readonly MockClock $clock, array &$keys)
            {
                $this->keys = &$keys;
            }

            public function refreshToken(AccountConfig $account, string $refreshToken): Token
            {
                $this->keys[] = $refreshToken;

                return new Token('tok-' . $refreshToken, 'Bearer', 300, $this->clock->now()->modify('+300 seconds'), null, 'sms', 1, 1);
            }

            public function issueToken(AccountConfig $account, string $username, string $password, string $scope = 'sms'): Token
            {
                TestCase::fail('Live account must NEVER call sandbox-only issueToken()');
            }
        };

        $manager = new TokenManager($authClient, new ArrayAdapter(), null, $clock);

        // 1. Static accessToken takes precedence even when username/password exist for WhatsApp/Legacy
        $staticAccount = new AccountConfig(name: 'static', accessToken: 'preissued-jwt', username: '850', password: 'pw');
        self::assertSame('preissued-jwt', $manager->getAccessToken($staticAccount));
        self::assertSame([], $refreshKeys);

        // 2. Large token_leeway (600 >= expiresIn 300) is clamped to 150s — no infinite refresh storm!
        $shortAccount = new AccountConfig(name: 'short', apiKey: 'sms-key', iysApiKey: 'iys-key', tokenLeeway: 600);
        self::assertSame('tok-sms-key', $manager->getAccessToken($shortAccount));
        $clock->sleep(10);
        self::assertSame('tok-sms-key', $manager->getAccessToken($shortAccount));
        self::assertSame(['sms-key'], $refreshKeys);

        // 3. Dedicated IYS scope uses iysApiKey and isolated cache entry
        self::assertSame('tok-iys-key', $manager->getAccessToken($shortAccount, 'iys'));
        self::assertSame(['sms-key', 'iys-key'], $refreshKeys);

        // 3b. Single shared apiKey across SMS + IYS shares ONE cached token without thrashing /token/refresh!
        $sharedAccount = new AccountConfig(name: 'shared', apiKey: 'shared-key');
        self::assertSame('tok-shared-key', $manager->getAccessToken($sharedAccount, 'sms'));
        self::assertSame('tok-shared-key', $manager->getAccessToken($sharedAccount, 'iys'));
        self::assertSame('tok-shared-key', $manager->getAccessToken($sharedAccount, 'sms'));
        self::assertSame(['sms-key', 'iys-key', 'shared-key'], $refreshKeys);

        // 4. Live account with only username/password (no api_key) throws ConfigurationException instead of calling /token
        $livePasswordOnly = new AccountConfig(name: 'live_legacy', sandbox: false, username: '850', password: 'pw');
        $this->expectException(ConfigurationException::class);
        $manager->getAccessToken($livePasswordOnly);
    }

    public function testFallsBackFromExpiredRotatedRefreshTokenToApiKeyAndSurvivesCacheOutage(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-10-01T12:00:00+03:00'));
        $usedRefreshTokens = [];
        $authClient = new class($clock, $usedRefreshTokens) implements AuthClientInterface {
            /** @var list<string> */
            public array $used;

            /** @param list<string> $used */
            public function __construct(private readonly MockClock $clock, array &$used)
            {
                $this->used = &$used;
            }

            public function refreshToken(AccountConfig $account, string $refreshToken): Token
            {
                $this->used[] = $refreshToken;
                if ($refreshToken === 'rotated-v1') {
                    throw new AuthenticationException('Rotated token invalidated', 401, AuthErrorCode::INVALID_REFRESH_TOKEN, 'invalid_refresh_token');
                }

                return new Token(
                    accessToken: 'jwt-' . count($this->used),
                    tokenType: 'Bearer',
                    expiresIn: 600,
                    expiresAt: $this->clock->now()->modify('+600 seconds'),
                    refreshToken: 'rotated-v' . count($this->used),
                    scope: 'sms',
                    userId: 1,
                    subUserId: 1,
                );
            }

            public function issueToken(AccountConfig $account, string $username, string $password, string $scope = 'sms'): Token
            {
                TestCase::fail('Live account must not call issueToken');
            }
        };

        // PSR-6 pool that always throws to simulate Redis outage; in-memory rotated token must survive!
        $brokenCache = new class implements CacheItemPoolInterface {
            public function getItem(string $key): CacheItemInterface
            {
                throw new RuntimeException('Redis connection refused');
            }

            /**
             * @return iterable<string, CacheItemInterface>
             */
            public function getItems(array $keys = []): iterable
            {
                return [];
            }

            public function hasItem(string $key): bool
            {
                return false;
            }

            public function clear(): bool
            {
                return false;
            }

            public function deleteItem(string $key): bool
            {
                throw new RuntimeException('Redis connection refused');
            }

            public function deleteItems(array $keys): bool
            {
                return false;
            }

            public function save(CacheItemInterface $item): bool
            {
                throw new RuntimeException('Redis connection refused');
            }

            public function saveDeferred(CacheItemInterface $item): bool
            {
                return false;
            }

            public function commit(): bool
            {
                return false;
            }
        };

        $manager = new TokenManager($authClient, $brokenCache, null, $clock);
        $account = new AccountConfig(name: 'prod', apiKey: 'primary-api-key', tokenLeeway: 60);

        self::assertSame('jwt-1', $manager->getAccessToken($account));
        $clock->sleep(560);
        // Should try in-memory rotated-v1 first (despite cache outage), catch INVALID_REFRESH_TOKEN, and fall back to primary-api-key!
        self::assertSame('jwt-3', $manager->getAccessToken($account));
        self::assertSame(['primary-api-key', 'rotated-v1', 'primary-api-key'], $usedRefreshTokens);

        // invalidate() must not crash even when cache pool throws
        $manager->invalidate($account);
    }

    public function testTokenClampsExtremeExpiresInAndRejectsBlankCachedAccessToken(): void
    {
        $now = new DateTimeImmutable('2026-10-01T12:00:00+00:00');
        $clamped = Token::fromApiResponse([
            'access_token' => '  jwt-huge  ',
            'expires_in' => '99999999999999999999',
        ], $now);

        self::assertSame('jwt-huge', $clamped->accessToken);
        self::assertSame(315360000, $clamped->expiresIn);
        self::assertSame($now->getTimestamp() + 315360000, $clamped->expiresAt->getTimestamp());

        self::assertNull(Token::fromCacheArray(['access_token' => '   ', 'expires_at' => $now->getTimestamp() + 60]));

        // Even if a custom AuthClient returns expiresIn = PHP_INT_MAX, TokenManager::storeToken() must not float-overflow PSR-6 expiresAfter()
        $authClient = new class($now) implements AuthClientInterface {
            public function __construct(private readonly DateTimeImmutable $now)
            {
            }

            public function refreshToken(AccountConfig $account, string $refreshToken): Token
            {
                return new Token('tok-max', 'Bearer', \PHP_INT_MAX, $this->now->modify('+1 day'), 'ref', 'sms', 1, 1);
            }

            public function issueToken(AccountConfig $account, string $username, string $password, string $scope = 'sms'): Token
            {
                return $this->refreshToken($account, $password);
            }
        };

        $cache = new ArrayAdapter();
        $manager = new TokenManager($authClient, $cache, null, new MockClock($now));
        $account = new AccountConfig(name: 'overflow_safe', apiKey: 'key-1');
        self::assertSame('tok-max', $manager->getAccessToken($account));
        self::assertCount(1, $cache->getValues());
    }
}
