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
 * Authenticated JSON HTTP client for Netgsm SMS API v3 (`/sms/v3`) with automatic
 * Bearer token injection, single 401 refresh-retry, query encoding, and typed error mapping.
 */
interface NetgsmHttpClientInterface
{
    /**
     * Executes an authenticated HTTP request against the account's SMS API v3 base URL.
     *
     * @param array<string, mixed>      $query   Query parameters (arrays are serialized as repeated keys)
     * @param array<string, mixed>|null $body    Optional JSON request body (sent uncompressed)
     * @param array<string, string>     $headers Additional HTTP headers (e.g. `x-client: enterprise`)
     *
     * @return array<string, mixed> Decoded JSON object payload (or empty array on 204 No Content)
     *
     * @throws ConfigurationException  when account authentication settings, path, or headers are invalid
     * @throws AuthenticationException on HTTP 401 authentication/token errors
     * @throws ApiException            on HTTP 4xx/5xx API errors
     * @throws TransportException      on network, timeout, or JSON serialization/decoding errors
     */
    public function request(
        AccountConfig $account,
        string $method,
        string $path,
        array $query = [],
        #[SensitiveParameter]
        ?array $body = null,
        array $headers = [],
    ): array;
}
