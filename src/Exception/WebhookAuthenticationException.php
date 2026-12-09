<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

/**
 * Thrown when an incoming Netgsm webhook fails custom authentication header verification.
 */
final class WebhookAuthenticationException extends NetgsmException
{
}
