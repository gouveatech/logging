<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Handler;

use GouveaTech\Logging\Contract\FormatterInterface;
use GouveaTech\Logging\Contract\HandlerInterface;
use GouveaTech\Logging\Formatter\TextFormatter;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogRecord;
use UnexpectedValueException;

/**
 * Base of the built-in handlers: a minimum level, a formatter, and a guard that refuses formatter output
 * spanning more than one line (which would let a message forge additional log entries).
 */
abstract class AbstractHandler implements HandlerInterface
{
    protected readonly FormatterInterface $formatter;

    public function __construct(protected readonly Level $level = Level::Debug, ?FormatterInterface $formatter = null)
    {
        $this->formatter = $formatter ?? new TextFormatter();
    }

    public function isHandling(Level $level): bool
    {
        return $level->value >= $this->level->value;
    }

    public function handle(LogRecord $record): void
    {
        if (!$this->isHandling($record->level)) {
            return;
        }

        $line = $this->formatter->format($record);
        $end = strlen($line) - 1;
        if ($end < 0 || $line[$end] !== "\n" || strpbrk(substr($line, 0, $end), "\r\n") !== false) {
            throw new UnexpectedValueException('A formatter must return exactly one line terminated by a line feed.');
        }

        $this->write($line, $record);
    }

    public function close(): void
    {
    }

    /** Delivers one complete, already validated line. */
    abstract protected function write(string $line, LogRecord $record): void;
}
