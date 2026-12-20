<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Clock;

use DateTimeImmutable;

/** Source of record timestamps; inject a fixed clock to make tests deterministic. */
interface ClockInterface
{
    public function now(): DateTimeImmutable;
}
