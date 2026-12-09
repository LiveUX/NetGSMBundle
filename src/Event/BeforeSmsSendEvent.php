<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched immediately before a send request (`send`, `sendOtp`, `sendFromTemplate`, `sendToDirectory`)
 * is transmitted to Netgsm SMS API v3.
 *
 * Listeners can inspect or mutate the outbound JSON payload (e.g. injecting a correlation `referenceId`
 * or `appName`) prior to HTTP execution.
 */
final class BeforeSmsSendEvent extends Event
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly string $account,
        public readonly bool $sandbox,
        public readonly string $operation,
        public readonly object $request,
        private array $payload,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function setPayload(array $payload): void
    {
        $this->payload = $payload;
    }
}
