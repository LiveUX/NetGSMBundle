<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Auth;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use SensitiveParameter;

/**
 * Coordinates Bearer access token acquisition, caching, distributed lock-safe rotation,
 * and automatic 401 recovery across Netgsm accounts and OAuth scopes.
 */
interface TokenManagerInterface
{
    /**
     * Returns a valid Bearer access token string for the given account (and optional OAuth scope),
     * refreshing via Auth API v3 if needed.
     */
    public function getAccessToken(AccountConfig $account, ?string $scope = null): string;

    /**
     * Handles an HTTP 401 `UNAUTHENTICATED` response by atomically checking whether a sibling
     * worker already rotated the token, and refreshing once if the rejected token is still current.
     */
    public function refreshAfterUnauthorized(
        AccountConfig $account,
        #[SensitiveParameter]
        string $rejectedAccessToken,
        ?string $scope = null,
    ): string;

    /**
     * Evicts any cached token entry for the given account (both in-memory and in the PSR-6 pool).
     */
    public function invalidate(AccountConfig $account, ?string $scope = null): void;
}
