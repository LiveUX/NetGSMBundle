<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

/**
 * Thrown on HTTP 404 (`NOT_FOUND`) when a job, webhook registration, blacklist entry, or endpoint does not exist.
 */
final class NotFoundException extends ApiException
{
}
