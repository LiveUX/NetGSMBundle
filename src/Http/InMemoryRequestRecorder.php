<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Http;

use Symfony\Contracts\Service\ResetInterface;

/**
 * O(1) ring-buffer request telemetry recorder with bounded capacity to prevent unbounded memory growth
 * in long-running Messenger workers or CLI scripts while preserving exact aggregate counters.
 */
final class InMemoryRequestRecorder implements RequestRecorderInterface, ResetInterface
{
    public const int MAX_RECORDS = 100;

    /** @var array<int, RecordedRequest> */
    private array $records = [];

    private int $head = 0;

    private int $totalRequestCount = 0;

    private int $totalErrorCount = 0;

    private float $totalDurationMs = 0.0;

    private int $droppedCount = 0;

    public function __construct(
        private readonly bool $enabled = false,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function record(RecordedRequest $entry): void
    {
        if (!$this->enabled) {
            return;
        }

        ++$this->totalRequestCount;
        if (!$entry->successful) {
            ++$this->totalErrorCount;
        }
        $this->totalDurationMs += $entry->durationMs;

        if (count($this->records) < self::MAX_RECORDS) {
            $this->records[] = $entry;

            return;
        }

        $this->records[$this->head] = $entry;
        $this->head = ($this->head + 1) % self::MAX_RECORDS;
        ++$this->droppedCount;
    }

    /**
     * @return list<RecordedRequest>
     */
    public function getRecords(): array
    {
        if ($this->head === 0) {
            return array_values($this->records);
        }

        return [
            ...array_slice($this->records, $this->head),
            ...array_slice($this->records, 0, $this->head),
        ];
    }

    public function getTotalRequestCount(): int
    {
        return $this->totalRequestCount;
    }

    public function getTotalErrorCount(): int
    {
        return $this->totalErrorCount;
    }

    public function getTotalDurationMs(): float
    {
        return $this->totalDurationMs;
    }

    public function getDroppedCount(): int
    {
        return $this->droppedCount;
    }

    public function reset(): void
    {
        $this->records = [];
        $this->head = 0;
        $this->totalRequestCount = 0;
        $this->totalErrorCount = 0;
        $this->totalDurationMs = 0.0;
        $this->droppedCount = 0;
    }
}
