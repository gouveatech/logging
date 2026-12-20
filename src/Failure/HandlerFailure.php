<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Failure;

/** A sanitised description of one failure: component and exception class only, never record data. */
final class HandlerFailure
{
    public function __construct(
        public readonly string $component,
        public readonly string $exceptionClass,
        public readonly string $reason,
    ) {
    }

    public function describe(): string
    {
        return sprintf('%s (%s: %s)', $this->component, $this->exceptionClass, $this->reason);
    }
}
