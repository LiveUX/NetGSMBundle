<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

/**
 * Thrown on HTTP 409 (`ALREADY_EXISTS`) when attempting to register a duplicate webhook or already-blacklisted numbers.
 */
final class ConflictException extends ApiException
{
}
