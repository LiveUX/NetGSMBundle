<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Event;

use LiveUX\NetgsmBundle\Exception\NetgsmExceptionInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when an outbound SMS, OTP, Template, or Directory send request throws a Netgsm exception.
 */
final class SmsSendFailedEvent extends Event
{
    public function __construct(
        public readonly string $account,
        public readonly bool $sandbox,
        public readonly string $operation,
        public readonly object $request,
        public readonly NetgsmExceptionInterface $exception,
    ) {
    }
}
