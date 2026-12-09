<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use DateTimeImmutable;

/**
 * Immutable telemetry entry captured for each Netgsm HTTP call when profiling is enabled.
 *
 * Sensitive fields (`Authorization`, `access_token`, `refresh_token`, `password`, `api_key`)
 * are scrubbed before recording so credentials never appear in the Symfony Web Profiler.
 */
final readonly class RecordedRequest
{
    /**
     * @param array<array-key, mixed>|null $requestSummary
     * @param array<array-key, mixed>|null $responseSummary
     */
    public function __construct(
        public string $account,
        public bool $sandbox,
        public string $api,
        public string $method,
        public string $endpoint,
        public int $statusCode,
        public float $durationMs,
        public DateTimeImmutable $occurredAt,
        public bool $successful,
        public ?string $jobId = null,
        public ?string $requestId = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
        public ?RateLimitInfo $rateLimit = null,
        public ?array $requestSummary = null,
        public ?array $responseSummary = null,
    ) {
    }
}
