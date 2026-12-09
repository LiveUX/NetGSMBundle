<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

/**
 * Thrown on HTTP 403 (`FORBIDDEN` or `E_SIGNATURE_REQUIRED`) when the account or sub-user lacks permission.
 */
final class ForbiddenException extends ApiException
{
}
