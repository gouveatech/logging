<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Clock;

use DateTimeImmutable;
use DateTimeZone;

/** Wall clock in UTC, with microsecond precision. */
final class SystemClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
