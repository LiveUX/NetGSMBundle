<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Auth;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use SensitiveParameter;

/**
 * Low-level HTTP client for Netgsm Authorization API v3 (`/auth/v3`).
 */
interface AuthClientInterface
{
    /**
     * Exchanges a Netgsm Portal API key or rotated refresh token via `POST /token/refresh`.
     *
     * @throws AuthenticationException on RFC 9457 auth/account errors (4xx/5xx)
     * @throws TransportException      on network, timeout, or JSON decoding errors
     */
    public function refreshToken(AccountConfig $account, #[SensitiveParameter] string $refreshToken): Token;

    /**
     * Issues a new access/refresh token pair via `POST /token` using username & password
     * (supported on Netgsm Sandbox demo accounts and password-grant endpoints).
     *
     * @throws AuthenticationException on RFC 9457 auth/account errors (4xx/5xx)
     * @throws TransportException      on network, timeout, or JSON decoding errors
     */
    public function issueToken(
        AccountConfig $account,
        string $username,
        #[SensitiveParameter]
        string $password,
        string $scope = 'sms',
    ): Token;
}
