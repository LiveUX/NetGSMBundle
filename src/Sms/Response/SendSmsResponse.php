<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Sms\Response;

use LiveUX\NetgsmBundle\Enum\SmsJobStatus;
use LiveUX\NetgsmBundle\Util\PayloadCaster;

/**
 * Response returned by `POST /send` and `POST /send/template` (`202 Accepted`).
 */
final readonly class SendSmsResponse
{
    /**
     * @param list<RejectedMessage> $rejectedItems
     */
    public function __construct(
        public string $jobId,
        public SmsJobStatus $status,
        public int $accepted,
        public int $rejected,
        public array $rejectedItems,
        public bool $rejectedItemsTruncated,
        public ?string $referenceId,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rejectedItems = [];
        if (is_array($data['rejectedItems'] ?? null)) {
            foreach ($data['rejectedItems'] as $item) {
                if (is_array($item)) {
                    $rejectedItems[] = RejectedMessage::fromArray($item);
                }
            }
        }

        return new self(
            jobId: PayloadCaster::toString($data['jobId'] ?? null),
            status: SmsJobStatus::tryFrom(PayloadCaster::toString($data['status'] ?? null)) ?? SmsJobStatus::QUEUED,
            accepted: PayloadCaster::toInt($data['accepted'] ?? null),
            rejected: PayloadCaster::toInt($data['rejected'] ?? null, count($rejectedItems)),
            rejectedItems: $rejectedItems,
            rejectedItemsTruncated: PayloadCaster::toBool($data['rejectedItemsTruncated'] ?? null, false),
            referenceId: PayloadCaster::toNullableString($data['referenceId'] ?? null),
        );
    }

    public function hasRejections(): bool
    {
        return $this->rejected > 0 || $this->rejectedItems !== [];
    }

    public function isScheduled(): bool
    {
        return $this->status === SmsJobStatus::SCHEDULED;
    }
}
