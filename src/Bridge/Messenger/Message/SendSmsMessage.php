<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Bridge\Messenger\Message;

use LiveUX\NetgsmBundle\Sms\Request\SendSmsRequest;

/**
 * Serializable Symfony Messenger command for asynchronous SMS dispatch (`POST /send`).
 */
final readonly class SendSmsMessage
{
    public function __construct(
        public SendSmsRequest $request,
        public ?string $account = null,
    ) {
    }
}
