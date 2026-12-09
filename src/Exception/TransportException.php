<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

/**
 * Thrown when network connectivity, TLS, timeout, or JSON decoding errors prevent communicating with Netgsm APIs.
 */
final class TransportException extends NetgsmException
{
}
