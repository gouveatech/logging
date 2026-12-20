<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Failure;

use GouveaTech\Logging\Contract\FailureReporterInterface;

/** Keeps failures in memory (bounded). Intended for tests and diagnostics endpoints. */
final class CollectingFailureReporter implements FailureReporterInterface
{
    /** @var list<HandlerFailure> */
    private array $failures = [];

    public function __construct(private readonly int $limit = 100)
    {
    }

    public function report(array $failures): void
    {
        foreach ($failures as $failure) {
            if (count($this->failures) < $this->limit) {
                $this->failures[] = $failure;
            }
        }
    }

    /** @return list<HandlerFailure> */
    public function failures(): array
    {
        return $this->failures;
    }
}
