<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Webhook\Payload;

/**
 * Parsed body of a Netgsm SMS v3 delivery report webhook (`POST` callback).
 */
final readonly class DeliveryReportWebhookPayload
{
    /**
     * @param list<DeliveryReportWebhookEntry> $entries
     */
    public function __construct(
        public array $entries,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $entries = [];
        if (is_array($data['numbers'] ?? null)) {
            foreach ($data['numbers'] as $row) {
                if (is_array($row) && !array_is_list($row)) {
                    $entries[] = DeliveryReportWebhookEntry::fromArray($row);
                }
            }
        }

        return new self(entries: $entries);
    }
}
