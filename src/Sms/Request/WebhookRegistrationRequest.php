<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Request;

use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use LiveUX\NetgsmBundle\Util\UrlValidator;
use LiveUX\NetgsmBundle\Util\VarDumperRedactor;
use LiveUX\NetgsmBundle\Webhook\WebhookHeaderVerifier;
use SensitiveParameter;

/**
 * Request payload for `POST /webhooks/report` and `POST /webhooks/inbox`.
 *
 * Netgsm requires `$url` to resolve exclusively to a public IP (no localhost or private networks).
 * Optional `$headers` must be a single printable ASCII `Name: value` line without newlines,
 * commas, or additional colons inside the value.
 */
final readonly class WebhookRegistrationRequest
{
    private const string PRINTABLE_ASCII_PATTERN = '/^[\x20-\x7E]+\z/';

    public string $url;

    public ?string $headers;

    public function __construct(
        #[SensitiveParameter]
        string $url,
        #[SensitiveParameter]
        ?string $headers = null,
    ) {
        VarDumperRedactor::register();
        $trimmedUrl = UrlValidator::assertPublicHttpUrl($url, 'WebhookRegistrationRequest url');

        $normalizedHeaders = null;
        if ($headers !== null && trim($headers) !== '') {
            $normalizedHeaders = self::validateAndNormalizeHeader($headers);
        }

        $this->url = $trimmedUrl;
        $this->headers = $normalizedHeaders;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'url' => SecretRedactor::redactUrlQuery($this->url),
            'headers' => $this->headers !== null ? '[REDACTED]' : null,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        $payload = ['url' => $this->url];

        if ($this->headers !== null) {
            $payload['headers'] = $this->headers;
        }

        return $payload;
    }

    private static function validateAndNormalizeHeader(#[SensitiveParameter] string $headers): string
    {
        if (str_contains($headers, "\r") || str_contains($headers, "\n") || str_contains($headers, "\0")) {
            throw new ConfigurationException('WebhookRegistrationRequest headers must be a single line without CR/LF or NUL characters.');
        }

        $trimmedHeaders = trim($headers);
        if (str_contains($trimmedHeaders, ',') || substr_count($trimmedHeaders, ':') !== 1) {
            throw new ConfigurationException('WebhookRegistrationRequest headers must be a single "Header-Name: value" line without commas or extra colons.');
        }

        [$name, $value] = explode(':', $trimmedHeaders, 2);
        $trimmedName = trim($name);
        $trimmedValue = trim($value);
        if ($trimmedName === '' || $trimmedValue === '') {
            throw new ConfigurationException('WebhookRegistrationRequest headers must contain a non-empty header name and value.');
        }

        if (preg_match(WebhookHeaderVerifier::RFC_HEADER_NAME_PATTERN, $trimmedName) !== 1) {
            throw new ConfigurationException(sprintf('WebhookRegistrationRequest header name "%s" contains invalid characters.', $trimmedName));
        }

        if (isset(WebhookHeaderVerifier::FORBIDDEN_AUTH_HEADERS[strtolower($trimmedName)])) {
            throw new ConfigurationException(sprintf('WebhookRegistrationRequest header "%s" is a reserved HTTP transport header and cannot be registered as a webhook secret.', $trimmedName));
        }

        if (preg_match(self::PRINTABLE_ASCII_PATTERN, $trimmedValue) !== 1) {
            throw new ConfigurationException('WebhookRegistrationRequest header value must contain only printable ASCII characters.');
        }

        return $trimmedName . ': ' . $trimmedValue;
    }
}
