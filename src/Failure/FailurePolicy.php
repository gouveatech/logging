<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Failure;

/**
 * What a logger does when a handler, a processor or the redactor fails. In every case all remaining handlers
 * still receive the record, and a failure is never silent.
 */
enum FailurePolicy
{
    /** Hand the failures to the {@see \GouveaTech\Logging\Contract\FailureReporterInterface} and continue. */
    case Report;

    /** Throw a {@see \GouveaTech\Logging\Exception\LoggingException} once every handler has been tried. */
    case Throw;
}
