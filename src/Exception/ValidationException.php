<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

/**
 * Thrown on HTTP 400 / 422 validation or business-rule rejections (`INVALID_REQUEST`, `REJECTED_HEADER`,
 * `REJECTED_IYS`, `INVALID_SEND_WINDOW`, `NO_DELIVERABLE_MESSAGES`).
 */
final class ValidationException extends ApiException
{
}
