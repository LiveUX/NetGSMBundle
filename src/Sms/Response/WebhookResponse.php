<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use LiveUX\NetgsmBundle\Util\VarDumperRedactor;
use SensitiveParameter;

/**
 * Response returned by `POST /webhooks/report` and `POST /webhooks/inbox` (`201 Created`).
 */
final readonly class WebhookResponse
{
    public function __construct(
        #[SensitiveParameter]
        public string $url,
        #[SensitiveParameter]
        public ?string $headers,
        public ?DateTimeImmutable $registeredAt,
    ) {
        VarDumperRedactor::register();
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'url' => SecretRedactor::redactUrlQuery($this->url),
            'headers' => $this->headers !== null ? '[REDACTED]' : null,
            'registeredAt' => $this->registeredAt,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            url: PayloadCaster::toString($data['url'] ?? null),
            headers: PayloadCaster::toNullableString($data['headers'] ?? null),
            registeredAt: DateTimeFormatter::parseNullableIso8601($data['registeredAt'] ?? null),
        );
    }
}
