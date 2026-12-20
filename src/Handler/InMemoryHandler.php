<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Handler;

use GouveaTech\Logging\Contract\HandlerInterface;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogRecord;
use InvalidArgumentException;

/** Keeps the newest records in memory (bounded), for tests and diagnostics. */
final class InMemoryHandler implements HandlerInterface
{
    /** @var list<LogRecord> */
    private array $records = [];
    private int $dropped = 0;

    public function __construct(private readonly Level $level = Level::Debug, private readonly int $maxRecords = 1000)
    {
        if ($maxRecords < 1) {
            throw new InvalidArgumentException('maxRecords must be at least 1.');
        }
    }

    public function isHandling(Level $level): bool
    {
        return $level->value >= $this->level->value;
    }

    public function handle(LogRecord $record): void
    {
        $this->records[] = $record;
        if (count($this->records) > $this->maxRecords) {
            array_shift($this->records);
            ++$this->dropped;
        }
    }

    /** @return list<LogRecord> */
    public function records(): array
    {
        return $this->records;
    }

    /** Number of records discarded because the buffer was full. */
    public function dropped(): int
    {
        return $this->dropped;
    }

    public function hasRecord(Level $level, string $messageFragment = ''): bool
    {
        foreach ($this->records as $record) {
            if ($record->level === $level && str_contains($record->message, $messageFragment)) {
                return true;
            }
        }

        return false;
    }

    public function clear(): void
    {
        $this->records = [];
        $this->dropped = 0;
    }

    public function close(): void
    {
    }
}
