<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Bridge\Messenger\Message;

use LiveUX\NetgsmBundle\Sms\Request\SendTemplateRequest;

/**
 * Serializable Symfony Messenger command for asynchronous template SMS dispatch (`POST /send/template`).
 */
final readonly class SendTemplateSmsMessage
{
    public function __construct(
        public SendTemplateRequest $request,
        public ?string $account = null,
    ) {
    }
}
