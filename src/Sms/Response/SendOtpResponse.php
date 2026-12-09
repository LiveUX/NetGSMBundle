<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Response returned by `POST /send/otp` (`202 Accepted`).
 */
final readonly class SendOtpResponse
{
    public function __construct(
        public string $jobId,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            jobId: PayloadCaster::toString($data['jobId'] ?? null),
        );
    }
}
