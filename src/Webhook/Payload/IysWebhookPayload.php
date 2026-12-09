<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook\Payload;

/**
 * Parsed body of a Netgsm IYS webhook (`POST` callback delivering a top-level JSON array of consent records).
 */
final readonly class IysWebhookPayload
{
    /**
     * @param list<IysWebhookEntry> $entries
     */
    public function __construct(
        public array $entries,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    public static function fromList(array $items): self
    {
        return new self(
            entries: array_map(static fn (array $row): IysWebhookEntry => IysWebhookEntry::fromArray($row), $items),
        );
    }
}
