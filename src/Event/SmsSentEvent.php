<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched after Netgsm accepts an outbound SMS, OTP, Template, or Directory job (`202 Accepted`).
 */
final class SmsSentEvent extends Event
{
    public function __construct(
        public readonly string $account,
        public readonly bool $sandbox,
        public readonly string $operation,
        public readonly string $jobId,
        public readonly object $request,
        public readonly object $response,
    ) {
    }
}
