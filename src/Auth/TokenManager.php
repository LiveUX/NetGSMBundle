<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Auth;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Event\TokenRefreshedEvent;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Http\HttpTransportHelper;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Thread- and cluster-safe Bearer token coordinator for Netgsm Authorization API v3.
 *
 * Because Netgsm invalidates the previous access token whenever `/token/refresh` is called,
 * this manager implements double-checked locking (when `symfony/lock` is available) backed by
 * a shared PSR-6 cache pool, non-blocking soft-leeway refresh with transient outage fallback,
 * and PSR-6 poll-first peer waiting on hard expiry so concurrent PHP workers never stampede.
 */
final class TokenManager implements TokenManagerInterface, ResetInterface
{
    private const int CACHE_RETENTION_BUFFER_SECONDS = 2592000; // 30 days to retain rotated refresh_token
    private const float MIN_LOCK_TTL_SECONDS = 30.0;
    private const int HARD_EXPIRY_SAFETY_SECONDS = 5;
    private const int MAX_MEMORY_TOKENS = 64;

    /** @var array<string, Token> */
    private array $memoryTokens = [];

    /** @var array<string, true> */
    private array $pinnedMemoryKeys = [];

    /** @var array<string, array{signature: string, token: Token}> */
    private array $hydratedCache = [];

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
        if ($account->accessToken !== null) {
            return $account->accessToken;
        }

        $effectiveScope = $this->resolveScope($account, $scope);
        $nowTs = $this->nowTimestamp();
        $cacheKey = $this->buildCacheKey($account, $effectiveScope);

        $l1Token = $this->getFromMemory($cacheKey);
        if ($l1Token !== null) {
            if (!$l1Token->isExpiredAtTimestamp($nowTs, $account->tokenLeeway)) {
                return $l1Token->accessToken;
            }
            // Stale L1 entry: check L2 PSR-6 once without locking in case a sibling worker already rotated the token.
            $candidate = $this->readToken($account, $effectiveScope, bypassMemory: true);
        } else {
            $candidate = $this->readToken($account, $effectiveScope);
        }

        if ($candidate !== null && !$candidate->isExpiredAtTimestamp($nowTs, $account->tokenLeeway)) {
            return $candidate->accessToken;
        }

        return $this->refreshWithLock($account, $effectiveScope, null, $candidate ?? $l1Token)->accessToken;
    }

    public function refreshAfterUnauthorized(
        AccountConfig $account,
        #[SensitiveParameter]
        string $rejectedAccessToken,
        ?string $scope = null,
    ): string {
        if ($account->accessToken !== null) {
            return $account->accessToken;
        }

        $effectiveScope = $this->resolveScope($account, $scope);

        return $this->refreshWithLock($account, $effectiveScope, $rejectedAccessToken, null)->accessToken;
    }

    public function invalidate(AccountConfig $account, ?string $scope = null): void
    {
        $effectiveScope = $this->resolveScope($account, $scope);
        $cacheKey = $this->buildCacheKey($account, $effectiveScope);
        unset($this->memoryTokens[$cacheKey], $this->pinnedMemoryKeys[$cacheKey], $this->hydratedCache[$cacheKey]);

        if ($this->cachePool === null) {
            return;
        }

        try {
            $this->cachePool->deleteItem($cacheKey);
        } catch (Throwable $e) {
            $this->logger?->warning('Failed to delete cached Netgsm token from PSR-6 pool.', [
                'account' => $account->name,
                'error' => SecretRedactor::sanitizeLogScalar($e->getMessage(), $account),
            ]);
        }
    }

    /**
     * Clears worker-local L1 memory cache when backed by a shared PSR-6 pool so sibling rotations are picked up.
     * Preserves `$hydratedCache` signatures so unchanged PSR-6 arrays skip regex/DateTimeImmutable re-hydration,
     * and preserves `$memoryTokens` when `cache_pool` is explicitly `null` to retain rotated `refresh_token`s.
     */
    public function reset(): void
    {
        if ($this->cachePool !== null) {
            $this->memoryTokens = [];
            $this->pinnedMemoryKeys = [];
        }
    }

    private function refreshWithLock(
        AccountConfig $account,
        string $scope,
        #[SensitiveParameter]
        ?string $rejectedAccessToken,
        ?Token $preLockCandidate,
    ): Token {
        $this->assertCanAuthenticate($account, $scope);

        $usableLeewayFallback = ($rejectedAccessToken === null && $preLockCandidate !== null && !$preLockCandidate->isHardExpiredAtTimestamp($this->nowTimestamp(), self::HARD_EXPIRY_SAFETY_SECONDS))
            ? $preLockCandidate
            : null;

        if ($this->lockFactory === null) {
            return $this->performDoubleCheckedRefresh($account, $scope, $rejectedAccessToken, $usableLeewayFallback);
        }

        [$lock, $acquired, $polledToken] = $this->acquireOrCoordinateWithPeer($account, $scope, $rejectedAccessToken, $usableLeewayFallback);
        if ($polledToken !== null) {
            return $polledToken;
        }

        try {
            return $this->performDoubleCheckedRefresh($account, $scope, $rejectedAccessToken, $usableLeewayFallback);
        } finally {
            if ($lock !== null && $acquired) {
                $this->releaseLockSafely($lock, $account);
            }
        }
    }

    /**
     * Attempts non-blocking lock acquisition first:
     * - If another worker holds the lock during the soft leeway window, returns `$usableLeewayFallback` in 0ms.
     * - If hard-expired or 401-rejected, polls PSR-6 with jittered sleeps so waiting workers pick up the peer's fresh token directly.
     *
     * @return array{0: ?LockInterface, 1: bool, 2: ?Token}
     */
    private function acquireOrCoordinateWithPeer(
        AccountConfig $account,
        string $scope,
        #[SensitiveParameter]
        ?string $rejectedAccessToken,
        ?Token $usableLeewayFallback,
    ): array {
        $lockTtl = $this->computeLockTtl($account, $scope);
        $lockName = 'liveux_netgsm.token_lock.' . $account->getCacheFingerprint($scope);

        try {
            $lock = $this->lockFactory?->createLock($lockName, $lockTtl);
            if ($lock === null) {
                return [null, false, null];
            }

            if ($lock->acquire(false)) {
                return [$lock, true, null];
            }

            if ($usableLeewayFallback !== null) {
                return [null, false, $usableLeewayFallback];
            }

            return $this->waitForPeerRefresh($lock, $account, $scope, $rejectedAccessToken);
        } catch (Throwable $e) {
            $this->logger?->warning('Failed to acquire distributed Netgsm token lock; proceeding without lock.', [
                'account' => $account->name,
                'error' => SecretRedactor::sanitizeLogScalar($e->getMessage(), $account),
            ]);

            return [null, false, null];
        }
    }

    /**
     * @return array{0: ?LockInterface, 1: bool, 2: ?Token}
     */
    private function waitForPeerRefresh(
        LockInterface $lock,
        AccountConfig $account,
        string $scope,
        #[SensitiveParameter]
        ?string $rejectedAccessToken,
    ): array {
        $maxWaitSeconds = min($account->timeout, 10.0);
        $deadline = microtime(true) + $maxWaitSeconds;

        while (microtime(true) < $deadline) {
            usleep(random_int(25_000, 65_000));

            $shared = $this->readToken($account, $scope, bypassMemory: true);
            if ($this->isUsableSharedToken($shared, $account->tokenLeeway, $rejectedAccessToken)) {
                /** @var Token $shared */
                return [null, false, $shared];
            }

            if ($lock->acquire(false)) {
                return [$lock, true, null];
            }
        }

        $acquired = $lock->acquire(true);

        return [$lock, $acquired, null];
    }

    private function isUsableSharedToken(?Token $token, int $leewaySeconds, #[SensitiveParameter] ?string $rejectedAccessToken): bool
    {
        if ($token === null || $token->isExpiredAtTimestamp($this->nowTimestamp(), $leewaySeconds)) {
            return false;
        }

        return $rejectedAccessToken === null || $token->accessToken !== $rejectedAccessToken;
    }

    private function computeLockTtl(AccountConfig $account, string $scope): float
    {
        $maxAttempts = 1;
        if ($account->hasApiKey($scope)) {
            ++$maxAttempts;
        }
        if ($this->supportsPasswordGrant($account) && $account->hasCredentials()) {
            ++$maxAttempts;
        }

        return max(self::MIN_LOCK_TTL_SECONDS, $account->timeout * (float) $maxAttempts + 5.0);
    }

    private function releaseLockSafely(LockInterface $lock, AccountConfig $account): void
    {
        try {
            $lock->release();
        } catch (Throwable $e) {
            $this->logger?->warning('Failed to release distributed Netgsm token lock.', [
                'account' => $account->name,
                'error' => SecretRedactor::sanitizeLogScalar($e->getMessage(), $account),
            ]);
        }
    }

    private function performDoubleCheckedRefresh(
        AccountConfig $account,
        string $scope,
        #[SensitiveParameter]
        ?string $rejectedAccessToken,
        ?Token $usableLeewayFallback,
    ): Token {
        $now = HttpTransportHelper::now($this->clock);
        $current = $this->readToken($account, $scope, bypassMemory: true);

        if ($current !== null && !$current->isExpired($now, $account->tokenLeeway)) {
            if ($rejectedAccessToken === null || $current->accessToken !== $rejectedAccessToken) {
                $this->storeInMemory($this->buildCacheKey($account, $scope), $current, $account->name === 'default');

                return $current;
            }
        }

        try {
            [$freshToken, $grantType] = $this->fetchFreshToken($account, $scope, $current);
        } catch (Throwable $e) {
            $fallback = $this->resolveTransientOutageFallback($e, $account, $current ?? $usableLeewayFallback, $rejectedAccessToken, $now->getTimestamp());
            if ($fallback !== null) {
                return $fallback;
            }

            // Mark a known 401-rejected access token as expired while retaining its rotated refreshToken for the next attempt.
            if ($rejectedAccessToken !== null && $current !== null && $current->accessToken === $rejectedAccessToken) {
                $this->storeToken($account, $scope, new Token(
                    accessToken: $current->accessToken,
                    tokenType: $current->tokenType,
                    expiresIn: $current->expiresIn,
                    expiresAt: $now->modify('-1 second'),
                    refreshToken: $current->refreshToken,
                    scope: $current->scope,
                    userId: $current->userId,
                    subUserId: $current->subUserId,
                ));
            }

            throw $e;
        }

        $this->storeToken($account, $scope, $freshToken);
        $this->notifyTokenRefreshed($account, $freshToken, $grantType);

        return $freshToken;
    }

    private function resolveTransientOutageFallback(
        Throwable $exception,
        AccountConfig $account,
        ?Token $candidate,
        #[SensitiveParameter]
        ?string $rejectedAccessToken,
        int $nowTimestamp,
    ): ?Token {
        if ($rejectedAccessToken !== null || $candidate === null || $candidate->isHardExpiredAtTimestamp($nowTimestamp, self::HARD_EXPIRY_SAFETY_SECONDS)) {
            return null;
        }

        $isTransient = $exception instanceof TransportException
            || ($exception instanceof AuthenticationException && $exception->isRetryable());

        if (!$isTransient) {
            return null;
        }

        $this->logger?->warning('Netgsm proactive token refresh failed during leeway window; continuing with still-valid cached token.', [
            'account' => $account->name,
            'error' => SecretRedactor::sanitizeLogScalar($exception->getMessage(), $account),
        ]);

        return $candidate;
    }

    private function notifyTokenRefreshed(AccountConfig $account, Token $freshToken, string $grantType): void
    {
        $this->logger?->info('Netgsm Bearer token refreshed.', [
            'account' => $account->name,
            'sandbox' => $account->sandbox,
            'grant_type' => $grantType,
            'expires_in' => $freshToken->expiresIn,
            'scope' => SecretRedactor::sanitizeLogScalar($freshToken->scope, $account),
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
        #[SensitiveParameter]
        string $refreshCandidate,
        #[SensitiveParameter]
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

        if (!$bypassMemory) {
            $memoryHit = $this->getFromMemory($cacheKey);
            if ($memoryHit !== null) {
                return $memoryHit;
            }
        }

        if ($this->cachePool === null) {
            return $this->memoryTokens[$cacheKey] ?? null;
        }

        try {
            $item = $this->cachePool->getItem($cacheKey);
            if (!$item->isHit()) {
                return $this->memoryTokens[$cacheKey] ?? null;
            }

            $raw = $item->get();
            if (!is_array($raw)) {
                return $this->memoryTokens[$cacheKey] ?? null;
            }

            $token = $this->hydrateCachedToken($cacheKey, $raw);
            if ($token !== null) {
                $this->storeInMemory($cacheKey, $token, $account->name === 'default');

                return $token;
            }

            return $this->memoryTokens[$cacheKey] ?? null;
        } catch (Throwable $e) {
            $this->logger?->warning('Failed to read cached Netgsm token from PSR-6 pool.', [
                'account' => $account->name,
                'error' => SecretRedactor::sanitizeLogScalar($e->getMessage(), $account),
            ]);

            return $this->memoryTokens[$cacheKey] ?? null;
        }
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    private function hydrateCachedToken(string $cacheKey, #[SensitiveParameter] array $raw): ?Token
    {
        $signature = $this->buildCacheArraySignature($raw);
        if ($signature !== null && isset($this->hydratedCache[$cacheKey]) && $this->hydratedCache[$cacheKey]['signature'] === $signature) {
            return $this->hydratedCache[$cacheKey]['token'];
        }

        /** @var array<string, mixed> $raw */
        $token = Token::fromCacheArray($raw);
        if ($token !== null && $signature !== null) {
            $this->rememberHydratedToken($cacheKey, $signature, $token);
        }

        return $token;
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    private function buildCacheArraySignature(#[SensitiveParameter] array $raw): ?string
    {
        $accessToken = $raw['access_token'] ?? null;
        $expiresAt = $raw['expires_at'] ?? null;
        if (!is_string($accessToken) || (!is_int($expiresAt) && !is_string($expiresAt))) {
            return null;
        }

        $refresh = is_string($raw['refresh_token'] ?? null) ? $raw['refresh_token'] : '';

        return hash('sha256', $accessToken . "\0" . (string) $expiresAt . "\0" . $refresh);
    }

    private function rememberHydratedToken(string $cacheKey, string $signature, Token $token): void
    {
        if (isset($this->hydratedCache[$cacheKey])) {
            unset($this->hydratedCache[$cacheKey]);
        } elseif (count($this->hydratedCache) >= self::MAX_MEMORY_TOKENS) {
            unset($this->hydratedCache[array_key_first($this->hydratedCache)]);
        }

        $this->hydratedCache[$cacheKey] = ['signature' => $signature, 'token' => $token];
    }

    private function storeToken(AccountConfig $account, string $scope, Token $token): void
    {
        $cacheKey = $this->buildCacheKey($account, $scope);
        $this->storeInMemory($cacheKey, $token, $account->name === 'default');

        $cacheArray = $token->toCacheArray();
        $signature = $this->buildCacheArraySignature($cacheArray);
        if ($signature !== null) {
            $this->rememberHydratedToken($cacheKey, $signature, $token);
        }

        if ($this->cachePool === null) {
            return;
        }

        try {
            $item = $this->cachePool->getItem($cacheKey);
            $item->set($cacheArray);
            $safeTtl = min($token->expiresIn, \PHP_INT_MAX - 86400) + 86400;
            $item->expiresAfter(max($safeTtl, self::CACHE_RETENTION_BUFFER_SECONDS));
            if (!$this->cachePool->save($item)) {
                $this->logger?->warning('PSR-6 cache pool returned false when saving Netgsm token.', [
                    'account' => $account->name,
                ]);
            }
        } catch (Throwable $e) {
            $extraSecrets = array_values(array_filter(
                [$token->accessToken, $token->refreshToken],
                static fn (?string $s): bool => $s !== null && $s !== '',
            ));
            $this->logger?->warning('Failed to persist Netgsm token in PSR-6 pool.', [
                'account' => $account->name,
                'error' => SecretRedactor::sanitizeLogScalar($e->getMessage(), $account, 200, $extraSecrets),
            ]);
        }
    }

    private function getFromMemory(string $cacheKey): ?Token
    {
        if (!isset($this->memoryTokens[$cacheKey])) {
            return null;
        }

        $token = $this->memoryTokens[$cacheKey];
        unset($this->memoryTokens[$cacheKey]);
        $this->memoryTokens[$cacheKey] = $token;

        return $token;
    }

    private function storeInMemory(string $cacheKey, Token $token, bool $pinAsDefault = false): void
    {
        if ($pinAsDefault) {
            $this->pinnedMemoryKeys[$cacheKey] = true;
        }

        if (isset($this->memoryTokens[$cacheKey])) {
            unset($this->memoryTokens[$cacheKey]);
        } elseif (count($this->memoryTokens) >= self::MAX_MEMORY_TOKENS) {
            $this->evictLeastRecentlyUsedMemoryToken();
        }

        $this->memoryTokens[$cacheKey] = $token;
    }

    private function evictLeastRecentlyUsedMemoryToken(): void
    {
        foreach (array_keys($this->memoryTokens) as $key) {
            if (!isset($this->pinnedMemoryKeys[$key])) {
                unset($this->memoryTokens[$key]);

                return;
            }
        }

        $oldestKey = array_key_first($this->memoryTokens);
        if ($oldestKey !== null) {
            unset($this->memoryTokens[$oldestKey], $this->pinnedMemoryKeys[$oldestKey]);
        }
    }

    private function resolveScope(AccountConfig $account, ?string $scope): string
    {
        return PayloadCaster::toTrimmedStringOrNull($scope) ?? $account->scope;
    }

    private function buildCacheKey(AccountConfig $account, string $scope): string
    {
        return 'liveux_netgsm_token_' . $account->getCacheFingerprint($scope);
    }

    private function nowTimestamp(): int
    {
        return $this->clock !== null ? $this->clock->now()->getTimestamp() : time();
    }
}
