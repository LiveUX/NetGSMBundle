# 4. Authentication v3, Token Caching & Multi-Worker Locking

## Why Coordinated Token Management Matters in Netgsm API v3

Per Netgsm's official Authorization API v3 specification:

1. Calling `POST /auth/v3/token/refresh` **immediately invalidates the previous access token**.
2. Every refresh returns a fresh `access_token` (typically valid for 24 hours / 86,400 seconds) and a `refresh_token` that must be persisted for subsequent refreshes.
3. Calling `/token/refresh` concurrently from multiple PHP-FPM processes or Messenger workers without coordination causes workers to invalidate each other's active JWTs.

## How `TokenManager` Solves This Automatically

`LiveUX\NetgsmBundle\Auth\TokenManager` implements an enterprise double-checked locking strategy:

1. **Fast Path (Zero Network Overhead):** Reads the cached `Token` from memory / PSR-6 cache (`cache_pool`). If `expiresAt > now + token_leeway`, the cached JWT is returned immediately.
2. **Distributed Lock Acquisition:** When the token is missing, expired, or inside the `token_leeway` window (default 300s), `TokenManager` acquires a blocking lock via `symfony/lock` (`lock_factory`) keyed per account fingerprint.
3. **Double-Checked Re-Read:** Once inside the lock, `TokenManager` re-reads the shared PSR-6 pool (bypassing in-memory cache). If another server/worker already refreshed the token while we waited, the fresh token is reused immediately without calling Netgsm Auth API.
4. **Rotated Refresh Retention:** Cached entries retain the latest rotated `refresh_token` for 30 days while checking `access_token` expiration in PHP, so subsequent refreshes always use the latest rotated token.
5. **Single 401 Recovery:** If Netgsm SMS API returns HTTP `401 UNAUTHENTICATED`, `NetgsmHttpClient` calls `TokenManager::refreshAfterUnauthorized($account, $failedAccessToken)` and transparently retries the SMS request **once**. If a sibling worker already refreshed the token in the meantime, no duplicate Auth call is made.
6. **Sandbox Fallback:** If a cached refresh token expires on a `username`/`password` account (such as Netgsm Sandbox), `TokenManager` seamlessly falls back to `POST /auth/v3/token`.

## Recommended Production Setup (Multi-Server / Multiple Workers)

Use a **shared** cache pool (Redis / Memcached / Doctrine DBAL) and a **distributed** Symfony Lock store (Redis / PDO / Memcached for multi-server clusters; Flock only for single-server multi-worker setups):

```yaml
# config/packages/cache.yaml
framework:
    cache:
        pools:
            cache.netgsm:
                adapter: cache.adapter.redis
```

```yaml
# config/packages/lock.yaml
framework:
    lock: '%env(REDIS_URL)%'
```

```yaml
# config/packages/liveux_netgsm.yaml
liveux_netgsm:
    cache_pool: cache.netgsm
    lock_factory: lock.default.factory
```

## Manual Token Invalidation

If you rotate your API key in the Netgsm portal, clear the cached token programmatically:

```php
$netgsmManager->invalidateToken('default');
```

Note that changing `api_key`, `username`, `sandbox`, or `auth_base_url` also automatically changes the account's cache fingerprint so stale tokens from previous credentials are never reused.
