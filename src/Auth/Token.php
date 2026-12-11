<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Auth;

use DateTimeImmutable;
use Exception;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\VarDumperRedactor;
use SensitiveParameter;

/**
 * Immutable Bearer token pair returned by Netgsm Authorization API v3.
 *
 * Serialization helpers allow safe persistence inside PSR-6 cache pools while preserving
 * the latest rotated `refreshToken` alongside `expiresAt`.
 */
final readonly class Token
{
    public const string BEARER_TOKEN_PATTERN = '/^[\x21-\x7E]{1,8192}\z/';

    private const int MAX_EXPIRES_IN = 315360000; // 10 years upper bound to prevent timestamp/TTL overflow

    public int $expiresAtTimestamp;

    public function __construct(
        #[SensitiveParameter]
        public string $accessToken,
        public string $tokenType,
        public int $expiresIn,
        public DateTimeImmutable $expiresAt,
        #[SensitiveParameter]
        public ?string $refreshToken,
        public string $scope,
        public int $userId,
        public int $subUserId,
    ) {
        VarDumperRedactor::register();
        $this->expiresAtTimestamp = $this->expiresAt->getTimestamp();
    }

    /**
     * Hydrates a Token from a Netgsm Authorization API v3 JSON payload.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws TransportException when required token fields are missing or malformed
     */
    public static function fromApiResponse(#[SensitiveParameter] array $data, DateTimeImmutable $now): self
    {
        $accessToken = PayloadCaster::toTrimmedStringOrNull($data['access_token'] ?? null);
        if ($accessToken === null || preg_match(self::BEARER_TOKEN_PATTERN, $accessToken) !== 1) {
            throw new TransportException('Netgsm Auth API returned an empty, missing, or malformed "access_token" field.');
        }

        $refreshToken = PayloadCaster::toTrimmedStringOrNull($data['refresh_token'] ?? null);
        if ($refreshToken !== null && preg_match(self::BEARER_TOKEN_PATTERN, $refreshToken) !== 1) {
            throw new TransportException('Netgsm Auth API returned a malformed "refresh_token" field.');
        }

        $expiresIn = self::normalizeExpiresIn($data['expires_in'] ?? null);
        $expiresAt = $now->modify(sprintf('+%d seconds', $expiresIn));

        return new self(
            accessToken: $accessToken,
            tokenType: PayloadCaster::toTrimmedStringOrNull($data['token_type'] ?? null) ?? 'Bearer',
            expiresIn: $expiresIn,
            expiresAt: $expiresAt,
            refreshToken: $refreshToken,
            scope: PayloadCaster::toTrimmedStringOrNull($data['scope'] ?? null) ?? 'sms',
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
            'expires_at' => $this->expiresAtTimestamp,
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
    public static function fromCacheArray(#[SensitiveParameter] array $data): ?self
    {
        $accessToken = PayloadCaster::toTrimmedStringOrNull($data['access_token'] ?? null);
        $expiresAtTs = PayloadCaster::toNullableInt($data['expires_at'] ?? null);

        if ($accessToken === null || $expiresAtTs === null || preg_match(self::BEARER_TOKEN_PATTERN, $accessToken) !== 1) {
            return null;
        }

        $refreshToken = PayloadCaster::toTrimmedStringOrNull($data['refresh_token'] ?? null);
        if ($refreshToken !== null && preg_match(self::BEARER_TOKEN_PATTERN, $refreshToken) !== 1) {
            return null;
        }

        try {
            $expiresAt = new DateTimeImmutable('@' . $expiresAtTs);
        } catch (Exception) {
            return null;
        }

        return new self(
            accessToken: $accessToken,
            tokenType: PayloadCaster::toTrimmedStringOrNull($data['token_type'] ?? null) ?? 'Bearer',
            expiresIn: self::normalizeExpiresIn($data['expires_in'] ?? null),
            expiresAt: $expiresAt,
            refreshToken: $refreshToken,
            scope: PayloadCaster::toTrimmedStringOrNull($data['scope'] ?? null) ?? 'sms',
            userId: PayloadCaster::toInt($data['user_id'] ?? null, 0),
            subUserId: PayloadCaster::toInt($data['sub_user_id'] ?? null, 0),
        );
    }

    /**
     * Masks bearer and refresh tokens in `var_dump()`, `print_r()`, and Symfony `VarDumper` dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'accessToken' => '[REDACTED]',
            'tokenType' => $this->tokenType,
            'expiresIn' => $this->expiresIn,
            'expiresAt' => $this->expiresAt,
            'refreshToken' => $this->refreshToken !== null ? '[REDACTED]' : null,
            'scope' => $this->scope,
            'userId' => $this->userId,
            'subUserId' => $this->subUserId,
        ];
    }

    /**
     * Returns whether this access token is expired or within the effective leeway of expiring.
     */
    public function isExpired(DateTimeImmutable $now, int $leewaySeconds = 300): bool
    {
        return $this->isExpiredAtTimestamp($now->getTimestamp(), $leewaySeconds);
    }

    /**
     * Zero-allocation Unix-timestamp expiry check used on the hot `TokenManager::getAccessToken()` path.
     */
    public function isExpiredAtTimestamp(int $unixTimestamp, int $leewaySeconds = 300): bool
    {
        $effectiveLeeway = min(max(0, $leewaySeconds), max(0, intdiv($this->expiresIn, 2)));

        return $this->expiresAtTimestamp <= ($unixTimestamp + $effectiveLeeway);
    }

    /**
     * Returns whether the token has reached its hard JWT expiration (within `$safetyMarginSeconds` of `expiresAt`).
     */
    public function isHardExpiredAtTimestamp(int $unixTimestamp, int $safetyMarginSeconds = 5): bool
    {
        return $this->expiresAtTimestamp <= ($unixTimestamp + max(0, $safetyMarginSeconds));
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
