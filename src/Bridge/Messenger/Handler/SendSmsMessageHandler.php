<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Bridge\Messenger\Handler;

use LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendSmsMessage;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Sms\Response\SendSmsResponse;

/**
 * Handles {@see SendSmsMessage} via the configured Netgsm account client.
 */
final readonly class SendSmsMessageHandler
{
    public function __construct(
        private NetgsmManagerInterface $manager,
    ) {
    }

    public function __invoke(SendSmsMessage $message): SendSmsResponse
    {
        return MessengerExceptionMapper::execute(
            fn (): SendSmsResponse => $this->manager->sms($message->account)->send($message->request),
        );
    }
}
