<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Bridge\Messenger\Handler;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendOtpMessage;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Sms\Response\SendOtpResponse;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Handles {@see SendOtpMessage} via the configured Netgsm account client.
 */
final readonly class SendOtpMessageHandler
{
    public function __construct(
        private NetgsmManagerInterface $manager,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function __invoke(SendOtpMessage $message): SendOtpResponse
    {
        if ($message->expiresAt !== null) {
            $now = $this->clock !== null ? $this->clock->now() : new DateTimeImmutable();
            if ($message->expiresAt <= $now) {
                throw new UnrecoverableMessageHandlingException('Skipped expired Netgsm OTP message.');
            }
        }

        return MessengerExceptionMapper::execute(
            fn (): SendOtpResponse => $this->manager->sms($message->account)->sendOtp($message->request),
        );
    }
}
