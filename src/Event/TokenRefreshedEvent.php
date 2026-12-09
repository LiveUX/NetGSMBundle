<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Event;

use DateTimeImmutable;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched whenever TokenManager acquires or refreshes a Netgsm Bearer access token.
 *
 * Exposes safe metadata only (no raw JWT or refresh token) so listeners can log, monitor,
 * or audit token rotations without risking credential exposure.
 */
final class TokenRefreshedEvent extends Event
{
    public function __construct(
        public readonly string $account,
        public readonly bool $sandbox,
        public readonly string $grantType,
        public readonly int $expiresIn,
        public readonly DateTimeImmutable $expiresAt,
        public readonly string $scope,
        public readonly int $userId,
        public readonly int $subUserId,
    ) {
    }
}
