<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use SensitiveParameter;

/**
 * Authenticated JSON HTTP client for Netgsm IYS API v1 (`/iys/v1`).
 *
 * Uses Bearer JWT authentication from {@see \LiveUX\NetgsmBundle\Auth\TokenManagerInterface},
 * encodes nested `deepObject` query parameters (`data[i][field]`), unwraps IYS's envelope,
 * and retries once on HTTP 401 token expiry.
 */
interface IysHttpClientInterface
{
    /**
     * @param array<string, mixed>      $query     Query parameters (supports nested arrays for bulk `/consents`)
     * @param array<string, mixed>|null $body      Optional JSON payload
     * @param string|null               $requestId Optional caller `X-Request-Id` header (8-64 chars)
     *
     * @return array<string, mixed> Decoded IYS envelope (`success`, `errorCode`, `message`, `data`)
     *
     * @throws ConfigurationException  when account authentication, path, or sandbox configuration is invalid for IYS
     * @throws AuthenticationException on HTTP 401 authentication/token errors
     * @throws ApiException            on HTTP 4xx/5xx or `success === false` envelope responses
     * @throws TransportException      on network, timeout, or JSON decoding errors
     */
    public function request(
        AccountConfig $account,
        string $method,
        string $path,
        #[SensitiveParameter]
        array $query = [],
        #[SensitiveParameter]
        ?array $body = null,
        ?string $requestId = null,
    ): array;
}
