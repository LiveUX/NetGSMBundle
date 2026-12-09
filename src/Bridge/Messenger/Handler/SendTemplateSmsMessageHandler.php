<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Bridge\Messenger\Handler;

use LiveUX\NetgsmBundle\Bridge\Messenger\Message\SendTemplateSmsMessage;
use LiveUX\NetgsmBundle\NetgsmManagerInterface;
use LiveUX\NetgsmBundle\Sms\Response\SendSmsResponse;

/**
 * Handles {@see SendTemplateSmsMessage} via the configured Netgsm account client.
 */
final readonly class SendTemplateSmsMessageHandler
{
    public function __construct(
        private NetgsmManagerInterface $manager,
    ) {
    }

    public function __invoke(SendTemplateSmsMessage $message): SendSmsResponse
    {
        return MessengerExceptionMapper::execute(
            fn (): SendSmsResponse => $this->manager->sms($message->account)->sendFromTemplate($message->request),
        );
    }
}
