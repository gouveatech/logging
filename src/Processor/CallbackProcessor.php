<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Processor;

use Closure;
use GouveaTech\Logging\Contract\ProcessorInterface;
use GouveaTech\Logging\LogRecord;

/**
 * Adapts a closure `fn (LogRecord): LogRecord`. The closure must not read request state from globals or
 * statics, or concurrent requests, Fibers and workers could share it.
 */
final class CallbackProcessor implements ProcessorInterface
{
    /** @param Closure(LogRecord): LogRecord $callback */
    public function __construct(private readonly Closure $callback)
    {
    }

    public function process(LogRecord $record): LogRecord
    {
        return ($this->callback)($record);
    }
}
