<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Internal;

use GouveaTech\Logging\Failure\HandlerFailure;
use GouveaTech\Logging\Formatter\TextFormatter;
use GouveaTech\Logging\Redaction\Redactor;
use Throwable;

/** @internal Builds failure descriptions that carry no record data and no control characters. */
final class FailureFactory
{
    private function __construct()
    {
    }

    public static function from(string $component, Throwable $error, Redactor $redactor): HandlerFailure
    {
        try {
            $reason = TextFormatter::escape($redactor->redactText($error->getMessage()));
        } catch (Throwable) {
            $reason = 'unavailable';
        }
        if (strlen($reason) > 300) {
            $reason = substr($reason, 0, 300) . '...';
        }

        return new HandlerFailure(TextFormatter::escape($component), get_debug_type($error), $reason);
    }
}
