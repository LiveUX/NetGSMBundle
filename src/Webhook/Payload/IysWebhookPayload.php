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
}
