<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

use LiveUX\NetgsmBundle\Enum\AuthErrorCode;
use LiveUX\NetgsmBundle\Http\RateLimitInfo;
use Throwable;

/**
 * Thrown when Netgsm Authorization API v3 rejects a token request or returns an RFC 9457 Problem response.
 */
final class AuthenticationException extends NetgsmException
{
    /**
     * @param array<string, list<string>> $errors       Validation field errors present on HTTP 422 responses
     * @param list<string>                $deniedScopes Scopes blocked on `service_not_activated` / `sub_user_not_permitted`
     */
    public function __construct(
        string $message,
        public readonly int $httpStatus,
        public readonly ?AuthErrorCode $errorCode = null,
        public readonly ?string $rawErrorCode = null,
        public readonly ?string $requestId = null,
        public readonly ?string $problemType = null,
        public readonly ?string $title = null,
        public readonly ?string $detail = null,
        public readonly ?string $instance = null,
        public readonly ?string $oauthError = null,
        public readonly ?string $oauthErrorDescription = null,
        public readonly array $errors = [],
        public readonly array $deniedScopes = [],
        public readonly ?int $retryAfter = null,
        public readonly ?RateLimitInfo $rateLimit = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }

    /**
     * Indicates whether the configured API key / refresh token is permanently invalid and must be regenerated in the portal.
     */
    public function isInvalidRefreshToken(): bool
    {
        return $this->errorCode === AuthErrorCode::INVALID_REFRESH_TOKEN;
    }

    /**
     * Indicates whether the failure is transient (HTTP 408, 429, 5xx, or transient Auth v3 codes) and safe to retry after backoff.
     */
    public function isRetryable(): bool
    {
        return $this->httpStatus === 408
            || $this->httpStatus === 429
            || ($this->httpStatus >= 500 && $this->httpStatus < 600)
            || in_array($this->errorCode, [
                AuthErrorCode::RATE_LIMITED,
                AuthErrorCode::SERVICE_UNAVAILABLE,
                AuthErrorCode::INTERNAL_ERROR,
            ], true);
    }
}
