<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

/**
 * Thrown on HTTP 429 (`RATE_LIMITED`) responses. Inspect `$retryAfter` or `$rateLimit` for backoff duration.
 *
 * Note: When Netgsm suspends outbound sending on an account (`"sending is suspended for this account"`),
 * no `Retry-After` header is returned and retrying cannot succeed without contacting Netgsm support;
 * {@see self::isAccountSuspended()} returns `true` and {@see self::isRetryable()} returns `false`.
 */
final class RateLimitException extends ApiException
{
    public function isAccountSuspended(): bool
    {
        return $this->apiMessage !== null && stripos($this->apiMessage, 'sending is suspended') !== false;
    }

    public function isRetryable(): bool
    {
        return !$this->isAccountSuspended();
    }
}
