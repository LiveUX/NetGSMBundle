<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * List of sender headers registered to the authenticated Netgsm account (`GET /senders`).
 */
final readonly class SendersResponse
{
    /**
     * @param list<SenderEntry> $senders
     */
    public function __construct(
        public int $count,
        public array $senders,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $senders = [];
        if (is_array($data['senders'] ?? null)) {
            foreach ($data['senders'] as $row) {
                if (is_array($row)) {
                    $senders[] = SenderEntry::fromArray($row);
                }
            }
        }

        return new self(
            count: PayloadCaster::toInt($data['count'] ?? null, count($senders)),
            senders: $senders,
        );
    }

    /**
     * Returns only sender headers currently marked as usable for SMS dispatch.
     *
     * @return list<SenderEntry>
     */
    public function getUsableSenders(): array
    {
        return array_values(array_filter(
            $this->senders,
            static fn (SenderEntry $entry): bool => $entry->usable,
        ));
    }
}
