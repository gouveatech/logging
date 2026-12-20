<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Failure;

use GouveaTech\Logging\Contract\FailureReporterInterface;

/** Writes one sanitised line per failure to the process error stream. Reporting itself never throws. */
final class StderrFailureReporter implements FailureReporterInterface
{
    /** @var resource|null */
    private $stream = null;

    public function report(array $failures): void
    {
        $this->stream ??= @fopen('php://stderr', 'ab') ?: null;
        if ($this->stream === null) {
            return;
        }
        foreach ($failures as $failure) {
            @fwrite($this->stream, '[gouveatech/logging] failure: ' . $failure->describe() . "\n");
        }
    }
}
