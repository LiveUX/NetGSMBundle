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
 * Shared HTTP transport for Netgsm's `https://api.netgsm.com.tr` endpoints
 * (Voice Message, Fax, and Landline) supporting XML, JSON, query POST, and streamable multipart uploads.
 */
interface LegacyHttpClientInterface
{
    /**
     * @throws ConfigurationException  when account username/password credentials or path are invalid, or sandbox blocks legacy APIs
     * @throws AuthenticationException on HTTP 401 errors
     * @throws ApiException            on non-2xx HTTP responses
     * @throws TransportException      on network or timeout errors
     */
    public function postXml(
        AccountConfig $account,
        string $api,
        string $path,
        #[SensitiveParameter]
        string $xml,
    ): string;

    /**
     * @param array<string, mixed> $payload
     *
     * @throws ConfigurationException  when account username/password credentials or path are invalid, or sandbox blocks legacy APIs
     * @throws AuthenticationException on HTTP 401 errors
     * @throws ApiException            on non-2xx HTTP responses
     * @throws TransportException      on network, timeout, or JSON encoding errors
     */
    public function postJson(
        AccountConfig $account,
        string $api,
        string $path,
        #[SensitiveParameter]
        array $payload,
    ): string;

    /**
     * @param array<string, string|int> $query
     *
     * @throws ConfigurationException  when account username/password credentials or path are invalid, or sandbox blocks legacy APIs
     * @throws AuthenticationException on HTTP 401 errors
     * @throws ApiException            on non-2xx HTTP responses
     * @throws TransportException      on network or timeout errors
     */
    public function postQuery(
        AccountConfig $account,
        string $api,
        string $path,
        #[SensitiveParameter]
        array $query,
    ): string;

    /**
     * @param array<string, string>                                                                                   $fields
     * @param array<string, array{path?: string, content?: string, filename?: string, mime?: string, maxBytes?: int}> $files
     *
     * @throws ConfigurationException  when account username/password credentials or path are invalid, or sandbox blocks legacy APIs
     * @throws AuthenticationException on HTTP 401 errors
     * @throws ApiException            on non-2xx HTTP responses
     * @throws TransportException      on network, timeout, or file read errors
     */
    public function postMultipart(
        AccountConfig $account,
        string $api,
        string $path,
        #[SensitiveParameter]
        array $fields,
        array $files = [],
    ): string;
}
