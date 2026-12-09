<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

use RuntimeException;

/**
 * Base exception for all runtime errors originating from LiveUX NetgsmBundle.
 */
class NetgsmException extends RuntimeException implements NetgsmExceptionInterface
{
}
