<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Exception;

use GouveaTech\Logging\Failure\HandlerFailure;
use RuntimeException;

/**
 * Thrown by a logger configured with {@see \GouveaTech\Logging\Failure\FailurePolicy::Throw} after every handler
 * has been given the record. The message never contains record data.
 */
final class LoggingException extends RuntimeException
{
    /** @param list<HandlerFailure> $failures */
    public function __construct(public readonly array $failures)
    {
        parent::__construct(sprintf('%d logging component(s) failed: %s', count($failures), implode('; ', array_map(
            static fn (HandlerFailure $failure): string => $failure->describe(),
            $failures,
        ))));
    }
}
