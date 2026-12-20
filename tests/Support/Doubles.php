<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests\Support;

use DateTimeImmutable;
use GouveaTech\Logging\Clock\ClockInterface;
use GouveaTech\Logging\Contract\FormatterInterface;
use GouveaTech\Logging\Contract\HandlerInterface;
use GouveaTech\Logging\Contract\ProcessorInterface;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogRecord;
use RuntimeException;

final class ThrowingHandler implements HandlerInterface
{
    public int $attempts = 0;

    public function __construct(private readonly string $message = 'handler exploded')
    {
    }

    public function isHandling(Level $level): bool
    {
        return true;
    }

    public function handle(LogRecord $record): void
    {
        ++$this->attempts;
        throw new RuntimeException($this->message);
    }

    public function close(): void
    {
        throw new RuntimeException('close failed');
    }
}

final class ThrowingIsHandling implements HandlerInterface
{
    public function isHandling(Level $level): bool
    {
        throw new RuntimeException('cannot decide');
    }

    public function handle(LogRecord $record): void
    {
    }

    public function close(): void
    {
    }
}

final class CountingClock implements ClockInterface
{
    public int $reads = 0;

    public function now(): DateTimeImmutable
    {
        ++$this->reads;

        return new DateTimeImmutable('2026-01-01T00:00:00+00:00');
    }
}

final class ThrowingProcessor implements ProcessorInterface
{
    public function process(LogRecord $record): LogRecord
    {
        throw new RuntimeException('processor exploded');
    }
}

final class SecretAddingProcessor implements ProcessorInterface
{
    public function process(LogRecord $record): LogRecord
    {
        return $record->withExtra($record->extra + ['password' => 'from-processor', 'note' => 'token=abc12345', 'tenant_id' => 'spoofed']);
    }
}

final class MultiLineFormatter implements FormatterInterface
{
    public function format(LogRecord $record): string
    {
        return $record->message . "\nsecond line\n";
    }
}

final class UnterminatedFormatter implements FormatterInterface
{
    public function format(LogRecord $record): string
    {
        return $record->message;
    }
}
