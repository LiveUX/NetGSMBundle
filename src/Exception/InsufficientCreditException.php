<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

/**
 * Thrown on HTTP 422 (`INSUFFICIENT_CREDIT`) when the Netgsm account lacks balance/package allowance for delivery.
 */
final class InsufficientCreditException extends ApiException
{
}
