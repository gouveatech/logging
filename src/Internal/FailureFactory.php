<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Internal;

use GouveaTech\Logging\Failure\HandlerFailure;
use GouveaTech\Logging\Formatter\TextFormatter;
use Throwable;

/** @internal Builds failure descriptions that carry no record data and no control characters. */
final class FailureFactory
{
    private function __construct()
    {
    }

    public static function from(string $component, Throwable $error): HandlerFailure
    {
        // Exception messages may contain arbitrary record data, credentials or personal information. Pattern
        // scanning cannot prove them safe, so never copy exception text into a report or LoggingException.
        return new HandlerFailure(TextFormatter::escape($component), get_debug_type($error), 'details omitted for confidentiality');
    }
}
