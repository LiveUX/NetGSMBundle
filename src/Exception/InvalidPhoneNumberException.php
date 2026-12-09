<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

/**
 * Thrown when a phone number cannot be normalized into a valid Netgsm SMS or OTP recipient format.
 */
final class InvalidPhoneNumberException extends NetgsmException
{
}
