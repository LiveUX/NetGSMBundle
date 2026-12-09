<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Enum\DirectoryReviewStatus;
use LiveUX\NetgsmBundle\Enum\SmsJobStatus;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Response returned by `POST /directory/send` (`202 Accepted`).
 */
final readonly class SendDirectoryResponse
{
    public function __construct(
        public string $jobId,
        public SmsJobStatus $status,
        public DirectoryReviewStatus $review,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            jobId: PayloadCaster::toString($data['jobId'] ?? null),
            status: SmsJobStatus::tryFrom(PayloadCaster::toString($data['status'] ?? null)) ?? SmsJobStatus::QUEUED,
            review: DirectoryReviewStatus::tryFrom(PayloadCaster::toString($data['review'] ?? null)) ?? DirectoryReviewStatus::UNKNOWN,
        );
    }

    public function requiresReview(): bool
    {
        return $this->review !== DirectoryReviewStatus::NONE;
    }
}
