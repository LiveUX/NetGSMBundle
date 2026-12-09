<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

/**
 * Response returned by `GET /senders/default` and `PUT /senders/default`.
 */
final readonly class DefaultSenderResponse
{
    public function __construct(
        public ?SenderEntry $sender,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $senderData = $data['sender'] ?? null;

        return new self(
            sender: is_array($senderData) && $senderData !== [] && !array_is_list($senderData)
                ? SenderEntry::fromArray($senderData)
                : null,
        );
    }
}
