<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Contract;

use GouveaTech\Logging\Failure\HandlerFailure;

/** Receives logging failures when the policy is {@see \GouveaTech\Logging\Failure\FailurePolicy::Report}. */
interface FailureReporterInterface
{
    /** @param list<HandlerFailure> $failures */
    public function report(array $failures): void;
}
