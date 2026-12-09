<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Response returned by `POST /cancel` when a scheduled SMS job is successfully cancelled.
 */
final readonly class CancelJobResponse
{
    public function __construct(
        public string $jobId,
        public ?DateTimeImmutable $cancelledAt,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            jobId: PayloadCaster::toString($data['jobId'] ?? null),
            cancelledAt: DateTimeFormatter::parseNullableIso8601($data['cancelledAt'] ?? null),
        );
    }
}
