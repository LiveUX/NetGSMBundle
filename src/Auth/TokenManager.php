<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Auth;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Event\TokenRefreshedEvent;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Thread- and cluster-safe Bearer token coordinator for Netgsm Authorization API v3.
 *
 * Because Netgsm invalidates the previous access token whenever `/token/refresh` is called,
 * this manager implements double-checked locking (when `symfony/lock` is available) backed by
 * a shared PSR-6 cache pool so concurrent PHP workers share a single active token without
 * invalidating one another.
 */
final class TokenManager implements TokenManagerInterface, ResetInterface
{
    private const int CACHE_RETENTION_BUFFER_SECONDS = 2592000; // 30 days to retain rotated refresh_token
    private const float MIN_LOCK_TTL_SECONDS = 30.0;
    private const int MAX_MEMORY_TOKENS = 64;

    /** @var array<string, Token> */
    private array $memoryTokens = [];

    public function __construct(
        private readonly AuthClientInterface $authClient,
        private readonly ?CacheItemPoolInterface $cachePool = null,
        private readonly ?LockFactory $lockFactory = null,
        private readonly ?ClockInterface $clock = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function getAccessToken(AccountConfig $account, ?string $scope = null): string
    {
        if ($account->hasStaticAccessToken()) {
            return (string) $account->accessToken;
        }

        $effectiveScope = $this->resolveScope($account, $scope);
        $now = $this->now();
        $cached = $this->readToken($account, $effectiveScope);
        if ($cached !== null && !$cached->isExpired($now, $account->tokenLeeway)) {
            return $cached->accessToken;
        }

        return $this->refreshWithLock($account, $effectiveScope, null)->accessToken;
    }

    public function refreshAfterUnauthorized(AccountConfig $account, string $rejectedAccessToken, ?string $scope = null): string
    {
        if ($account->hasStaticAccessToken()) {
            return (string) $account->accessToken;
        }

        $effectiveScope = $this->resolveScope($account, $scope);

        return $this->refreshWithLock($account, $effectiveScope, $rejectedAccessToken)->accessToken;
    }

    public function invalidate(AccountConfig $account, ?string $scope = null): void
    {
        $effectiveScope = $this->resolveScope($account, $scope);
        $cacheKey = $this->buildCacheKey($account, $effectiveScope);
        unset($this->memoryTokens[$cacheKey]);

        if ($this->cachePool === null) {
            return;
        }

        try {
            $this->cachePool->deleteItem($cacheKey);
        } catch (Throwable $e) {
            $this->logger?->warning('Failed to delete cached Netgsm token from PSR-6 pool.', [
                'account' => $account->name,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function reset(): void
    {
        if ($this->cachePool !== null) {
            $this->memoryTokens = [];
        }
    }

    private function refreshWithLock(AccountConfig $account, string $scope, ?string $rejectedAccessToken): Token
    {
        $this->assertCanAuthenticate($account, $scope);

        $lockTtl = max(self::MIN_LOCK_TTL_SECONDS, $account->timeout * 2.0 + 10.0);
        $lock = null;
        $acquired = false;

        if ($this->lockFactory !== null) {
            try {
                $lock = $this->lockFactory->createLock('liveux_netgsm.token_lock.' . $account->getCacheFingerprint($scope), $lockTtl);
                $acquired = $lock->acquire(true);
            } catch (Throwable $e) {
                $this->logger?->warning('Failed to acquire distributed Netgsm token lock; proceeding without lock.', [
                    'account' => $account->name,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        try {
            return $this->performDoubleCheckedRefresh($account, $scope, $rejectedAccessToken);
        } finally {
            if ($lock !== null && $acquired) {
                try {
                    $lock->release();
                } catch (Throwable $e) {
                    $this->logger?->warning('Failed to release distributed Netgsm token lock.', [
                        'account' => $account->name,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    private function performDoubleCheckedRefresh(AccountConfig $account, string $scope, ?string $rejectedAccessToken): Token
    {
        $now = $this->now();
        // Force read from shared cache pool in case a sibling worker refreshed while we waited for the lock.
        $current = $this->readToken($account, $scope, bypassMemory: true);

        if ($current !== null && !$current->isExpired($now, $account->tokenLeeway)) {
            if ($rejectedAccessToken === null || $current->accessToken !== $rejectedAccessToken) {
                $this->storeInMemory($this->buildCacheKey($account, $scope), $current);

                return $current;
            }
        }

        [$freshToken, $grantType] = $this->fetchFreshToken($account, $scope, $current);
        $this->storeToken($account, $scope, $freshToken);

        $this->logger?->info('Netgsm Bearer token refreshed.', [
            'account' => $account->name,
            'sandbox' => $account->sandbox,
            'grant_type' => $grantType,
            'expires_in' => $freshToken->expiresIn,
            'scope' => $freshToken->scope,
        ]);

        $this->eventDispatcher?->dispatch(new TokenRefreshedEvent(
            account: $account->name,
            sandbox: $account->sandbox,
            grantType: $grantType,
            expiresIn: $freshToken->expiresIn,
            expiresAt: $freshToken->expiresAt,
            scope: $freshToken->scope,
            userId: $freshToken->userId,
            subUserId: $freshToken->subUserId,
        ));

        return $freshToken;
    }

    /**
     * @return array{0: Token, 1: string}
     */
    private function fetchFreshToken(AccountConfig $account, string $scope, ?Token $existingToken): array
    {
        $canUsePasswordGrant = $this->supportsPasswordGrant($account);
        $effectiveApiKey = $account->getEffectiveApiKey($scope);

        // In Sandbox, prefer password grant when username/password exist so a leftover live apiKey is not sent to Sandbox.
        if ($account->sandbox && $account->hasCredentials() && ($existingToken === null || $existingToken->refreshToken === null)) {
            return $this->issuePasswordToken($account, $scope);
        }

        $refreshCandidate = ($existingToken !== null ? $existingToken->refreshToken : null) ?? $effectiveApiKey;
        if ($refreshCandidate !== null) {
            return $this->refreshWithFallback($account, $scope, $refreshCandidate, $effectiveApiKey, $canUsePasswordGrant);
        }

        if ($canUsePasswordGrant && $account->hasCredentials()) {
            return $this->issuePasswordToken($account, $scope);
        }

        throw new ConfigurationException(sprintf('Netgsm live account "%s" requires "api_key" (or static "access_token") for Auth API v3. Username/password grant is only available on Netgsm Sandbox.', $account->name));
    }

    /**
     * @return array{0: Token, 1: string}
     */
    private function refreshWithFallback(
        AccountConfig $account,
        string $scope,
        string $refreshCandidate,
        ?string $effectiveApiKey,
        bool $canUsePasswordGrant,
    ): array {
        try {
            return [$this->authClient->refreshToken($account, $refreshCandidate), 'refresh_token'];
        } catch (AuthenticationException $e) {
            if (!$e->isInvalidRefreshToken()) {
                throw $e;
            }

            if (!($account->sandbox && $account->hasCredentials()) && $effectiveApiKey !== null && $effectiveApiKey !== $refreshCandidate) {
                try {
                    return [$this->authClient->refreshToken($account, $effectiveApiKey), 'refresh_token'];
                } catch (AuthenticationException $retryException) {
                    if (!$canUsePasswordGrant || !$account->hasCredentials() || !$retryException->isInvalidRefreshToken()) {
                        throw $retryException;
                    }
                }
            }

            if ($canUsePasswordGrant && $account->hasCredentials()) {
                return $this->issuePasswordToken($account, $scope);
            }

            throw $e;
        }
    }

    /**
     * @return array{0: Token, 1: string}
     */
    private function issuePasswordToken(AccountConfig $account, string $scope): array
    {
        return [
            $this->authClient->issueToken($account, (string) $account->username, (string) $account->password, $scope),
            'password',
        ];
    }

    private function assertCanAuthenticate(AccountConfig $account, string $scope): void
    {
        if ($account->hasApiKey($scope)) {
            return;
        }

        if ($account->hasCredentials()) {
            if ($this->supportsPasswordGrant($account)) {
                return;
            }

            throw new ConfigurationException(sprintf('Netgsm live account "%s" requires "api_key" (or static "access_token") for Auth API v3. Username/password grant (`POST /auth/v3/token`) is only supported on Netgsm Sandbox.', $account->name));
        }

        throw new ConfigurationException(sprintf('Netgsm account "%s" has no credentials configured. Set "api_key", "access_token", or (for Sandbox) "username"/"password".', $account->name));
    }

    private function supportsPasswordGrant(AccountConfig $account): bool
    {
        return $account->sandbox || $account->authBaseUrl !== null;
    }

    private function readToken(AccountConfig $account, string $scope, bool $bypassMemory = false): ?Token
    {
        $cacheKey = $this->buildCacheKey($account, $scope);

        if (!$bypassMemory && isset($this->memoryTokens[$cacheKey])) {
            return $this->memoryTokens[$cacheKey];
        }

        if ($this->cachePool === null) {
            return $this->memoryTokens[$cacheKey] ?? null;
        }

        try {
            $item = $this->cachePool->getItem($cacheKey);
            if (!$item->isHit()) {
                return null;
            }

            $raw = $item->get();
            if (!is_array($raw)) {
                return null;
            }

            $token = Token::fromCacheArray($raw);
            if ($token !== null) {
                $this->storeInMemory($cacheKey, $token);
            }

            return $token;
        } catch (Throwable $e) {
            $this->logger?->warning('Failed to read cached Netgsm token from PSR-6 pool.', [
                'account' => $account->name,
                'error' => $e->getMessage(),
            ]);

            return $this->memoryTokens[$cacheKey] ?? null;
        }
    }

    private function storeToken(AccountConfig $account, string $scope, Token $token): void
    {
        $cacheKey = $this->buildCacheKey($account, $scope);
        $this->storeInMemory($cacheKey, $token);

        if ($this->cachePool === null) {
            return;
        }

        try {
            $item = $this->cachePool->getItem($cacheKey);
            $item->set($token->toCacheArray());
            $safeTtl = min($token->expiresIn, \PHP_INT_MAX - 86400) + 86400;
            $item->expiresAfter(max($safeTtl, self::CACHE_RETENTION_BUFFER_SECONDS));
            if (!$this->cachePool->save($item)) {
                $this->logger?->warning('PSR-6 cache pool returned false when saving Netgsm token.', [
                    'account' => $account->name,
                ]);
            }
        } catch (Throwable $e) {
            $this->logger?->warning('Failed to persist Netgsm token in PSR-6 pool.', [
                'account' => $account->name,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function storeInMemory(string $cacheKey, Token $token): void
    {
        if (!isset($this->memoryTokens[$cacheKey]) && count($this->memoryTokens) >= self::MAX_MEMORY_TOKENS) {
            $oldestKey = array_key_first($this->memoryTokens);
            if ($oldestKey !== null) {
                unset($this->memoryTokens[$oldestKey]);
            }
        }

        $this->memoryTokens[$cacheKey] = $token;
    }

    private function resolveScope(AccountConfig $account, ?string $scope): string
    {
        if ($scope !== null && trim($scope) !== '') {
            return trim($scope);
        }

        return $account->scope;
    }

    private function buildCacheKey(AccountConfig $account, string $scope): string
    {
        return 'liveux_netgsm_token_' . $account->getCacheFingerprint($scope);
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock !== null ? $this->clock->now() : new DateTimeImmutable();
    }
}
