<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Bridge\Messenger\Message;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Sms\Request\SendOtpRequest;

/**
 * Serializable Symfony Messenger command for asynchronous OTP SMS dispatch (`POST /send/otp`).
 *
 * Optionally set `$expiresAt` so delayed queues skip dispatching already-expired OTP codes.
 */
final readonly class SendOtpMessage
{
    public function __construct(
        public SendOtpRequest $request,
        public ?string $account = null,
        public ?DateTimeImmutable $expiresAt = null,
    ) {
    }
}
