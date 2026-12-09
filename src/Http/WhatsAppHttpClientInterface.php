<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\TransportException;

/**
 * Authenticated HTTP client for Netgsm WhatsApp API v1 (`https://whatsappapi.netgsm.com.tr/v1/netgsm/whatsapp`).
 *
 * Uses HTTP Basic Auth (`username:password`) and supports both JSON and multipart file uploads.
 */
interface WhatsAppHttpClientInterface
{
    /**
     * @param array<string, mixed>|null $body Optional JSON body
     *
     * @return array<string, mixed> Decoded JSON envelope (`status`, `data`, etc.)
     *
     * @throws ConfigurationException  when username/password credentials are missing
     * @throws AuthenticationException on HTTP 401 errors
     * @throws ApiException            on HTTP 4xx/5xx or `status === false` responses
     * @throws TransportException      on network, timeout, or JSON decoding errors
     */
    public function requestJson(
        AccountConfig $account,
        string $method,
        string $path,
        ?array $body = null,
    ): array;

    /**
     * Executes a `multipart/form-data` POST upload against Netgsm WhatsApp API v1.
     *
     * @param array<string, string>                                                                   $fields
     * @param array<string, array{path?: string, content?: string, filename?: string, mime?: string}> $files
     *
     * @return array<string, mixed>
     *
     * @throws ConfigurationException  when username/password credentials are missing or sandbox blocks WhatsApp API
     * @throws AuthenticationException on HTTP 401 errors
     * @throws ApiException            on HTTP 4xx/5xx or `status === false` responses
     * @throws TransportException      on network, timeout, file read, or JSON decoding errors
     */
    public function requestMultipart(
        AccountConfig $account,
        string $path,
        array $fields,
        array $files,
    ): array;
}
