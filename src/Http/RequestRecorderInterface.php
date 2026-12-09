<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

/**
 * Collects sanitized HTTP request telemetry for diagnostics and Symfony Web Profiler inspection.
 */
interface RequestRecorderInterface
{
    public function isEnabled(): bool;

    public function record(RecordedRequest $entry): void;

    /**
     * @return list<RecordedRequest>
     */
    public function getRecords(): array;

    public function reset(): void;
}
