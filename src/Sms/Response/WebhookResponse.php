<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Response returned by `POST /webhooks/report` and `POST /webhooks/inbox` (`201 Created`).
 */
final readonly class WebhookResponse
{
    public function __construct(
        public string $url,
        public ?string $headers,
        public ?DateTimeImmutable $registeredAt,
    ) {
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
