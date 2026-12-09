<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Enum\ApiErrorCode;
use LiveUX\NetgsmBundle\Http\RateLimitInfo;
use LiveUX\NetgsmBundle\Sms\Response\ApiViolation;
use LiveUX\NetgsmBundle\Sms\Response\RejectedMessage;
use Throwable;

/**
 * Represents an HTTP error response conforming to Netgsm SMS API v3's `ApiError` contract.
 *
 * Always inspect `$requestId` when contacting Netgsm technical support for trace correlation.
 */
class ApiException extends NetgsmException
{
    /**
     * @param list<ApiViolation>    $violations
     * @param list<RejectedMessage> $rejectedItems
     */
    public function __construct(
        string $message,
        public readonly int $httpStatus,
        public readonly ?ApiErrorCode $errorCode = null,
        public readonly ?string $rawErrorCode = null,
        public readonly ?string $apiMessage = null,
        public readonly ?string $requestId = null,
        public readonly ?DateTimeImmutable $timestamp = null,
        public readonly array $violations = [],
        public readonly array $rejectedItems = [],
        public readonly bool $rejectedItemsTruncated = false,
        public readonly ?int $retryAfter = null,
        public readonly ?RateLimitInfo $rateLimit = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }

    /**
     * Indicates whether the API response signals a transient server or rate-limit condition safe to retry.
     *
     * Note: `QUEUE_UNCONFIRMED` (HTTP 504) is explicitly non-retryable because Netgsm may have already
     * accepted the SMS batch and blind retries risk duplicate deliveries.
     */
    public function isRetryable(): bool
    {
        if ($this->errorCode === ApiErrorCode::QUEUE_UNCONFIRMED) {
            return false;
        }

        return in_array($this->httpStatus, [408, 429, 502, 503, 504], true)
            || $this->errorCode === ApiErrorCode::RATE_LIMITED
            || $this->errorCode === ApiErrorCode::SERVICE_UNAVAILABLE;
    }
}
