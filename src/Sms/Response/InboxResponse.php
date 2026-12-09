<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Inbound SMS listing returned by `GET /inbox`.
 */
final readonly class InboxResponse
{
    /**
     * @param list<InboxMessage> $messages
     */
    public function __construct(
        public int $count,
        public array $messages,
        public bool $truncated,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $messages = [];
        if (is_array($data['messages'] ?? null)) {
            foreach ($data['messages'] as $row) {
                if (is_array($row)) {
                    $messages[] = InboxMessage::fromArray($row);
                }
            }
        }

        return new self(
            count: PayloadCaster::toInt($data['count'] ?? null, count($messages)),
            messages: $messages,
            truncated: PayloadCaster::toBool($data['truncated'] ?? null, false),
        );
    }
}
