<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Auth;

use DateTimeImmutable;
use Exception;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Immutable Bearer token pair returned by Netgsm Authorization API v3.
 *
 * Serialization helpers allow safe persistence inside PSR-6 cache pools while preserving
 * the latest rotated `refreshToken` alongside `expiresAt`.
 */
final readonly class Token
{
    private const int MAX_EXPIRES_IN = 315360000; // 10 years upper bound to prevent timestamp/TTL overflow

    public function __construct(
        public string $accessToken,
        public string $tokenType,
        public int $expiresIn,
        public DateTimeImmutable $expiresAt,
        public ?string $refreshToken,
        public string $scope,
        public int $userId,
        public int $subUserId,
    ) {
    }

    /**
     * Hydrates a Token from a Netgsm Authorization API v3 JSON payload.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws TransportException when required token fields are missing
     */
    public static function fromApiResponse(array $data, DateTimeImmutable $now): self
    {
        $accessToken = is_string($data['access_token'] ?? null) ? trim($data['access_token']) : '';
        if ($accessToken === '') {
            throw new TransportException('Netgsm Auth API returned an empty or missing "access_token" field.');
        }

        $expiresIn = self::normalizeExpiresIn($data['expires_in'] ?? null);
        $expiresAt = $now->setTimestamp($now->getTimestamp() + $expiresIn);

        $refreshToken = is_string($data['refresh_token'] ?? null) && trim($data['refresh_token']) !== ''
            ? trim($data['refresh_token'])
            : null;

        return new self(
            accessToken: $accessToken,
            tokenType: is_string($data['token_type'] ?? null) && trim($data['token_type']) !== '' ? trim($data['token_type']) : 'Bearer',
            expiresIn: $expiresIn,
            expiresAt: $expiresAt,
            refreshToken: $refreshToken,
            scope: is_string($data['scope'] ?? null) && trim($data['scope']) !== '' ? trim($data['scope']) : 'sms',
            userId: PayloadCaster::toInt($data['user_id'] ?? null, 0),
            subUserId: PayloadCaster::toInt($data['sub_user_id'] ?? null, 0),
        );
    }

    /**
     * Serializes the token to a plain associative array suitable for PSR-6 cache storage.
     *
     * @return array<string, mixed>
     */
    public function toCacheArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'token_type' => $this->tokenType,
            'expires_in' => $this->expiresIn,
            'expires_at' => $this->expiresAt->getTimestamp(),
            'refresh_token' => $this->refreshToken,
            'scope' => $this->scope,
            'user_id' => $this->userId,
            'sub_user_id' => $this->subUserId,
        ];
    }

    /**
     * Restores a cached Token array, returning `null` if the cached payload is corrupted.
     *
     * @param array<string, mixed> $data
     */
    public static function fromCacheArray(array $data): ?self
    {
        $accessToken = is_string($data['access_token'] ?? null) ? trim($data['access_token']) : '';
        $expiresAtTs = PayloadCaster::toNullableInt($data['expires_at'] ?? null);

        if ($accessToken === '' || $expiresAtTs === null) {
            return null;
        }

        try {
            $expiresAt = new DateTimeImmutable('@' . $expiresAtTs);
        } catch (Exception) {
            return null;
        }

        $tokenType = is_string($data['token_type'] ?? null) && trim($data['token_type']) !== '' ? trim($data['token_type']) : 'Bearer';
        $refreshToken = is_string($data['refresh_token'] ?? null) && trim($data['refresh_token']) !== '' ? trim($data['refresh_token']) : null;
        $scope = is_string($data['scope'] ?? null) && trim($data['scope']) !== '' ? trim($data['scope']) : 'sms';

        return new self(
            accessToken: $accessToken,
            tokenType: $tokenType,
            expiresIn: self::normalizeExpiresIn($data['expires_in'] ?? null),
            expiresAt: $expiresAt,
            refreshToken: $refreshToken,
            scope: $scope,
            userId: PayloadCaster::toInt($data['user_id'] ?? null, 0),
            subUserId: PayloadCaster::toInt($data['sub_user_id'] ?? null, 0),
        );
    }

    /**
     * Returns whether this access token is expired or within the effective leeway of expiring.
     *
     * Leeway is automatically capped to half of `$this->expiresIn` so a large `token_leeway`
     * value can never cause an infinite refresh loop on short-lived tokens.
     */
    public function isExpired(DateTimeImmutable $now, int $leewaySeconds = 300): bool
    {
        $effectiveLeeway = min(max(0, $leewaySeconds), max(0, intdiv($this->expiresIn, 2)));
        $effectiveThreshold = $now->getTimestamp() + $effectiveLeeway;

        return $this->expiresAt->getTimestamp() <= $effectiveThreshold;
    }

    private static function normalizeExpiresIn(mixed $value): int
    {
        $parsed = PayloadCaster::toNullableInt($value);
        if ($parsed === null) {
            if (is_string($value) && ctype_digit(trim($value))) {
                return self::MAX_EXPIRES_IN;
            }

            return 86400;
        }

        return min(max(1, $parsed), self::MAX_EXPIRES_IN);
    }
}
