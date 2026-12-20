<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Clock;

use DateTimeImmutable;
use DateTimeZone;

/** Deterministic clock for tests. It only moves when {@see self::set()} or {@see self::advance()} is called. */
final class FixedClock implements ClockInterface
{
    private DateTimeImmutable $now;

    public function __construct(DateTimeImmutable|string $now = '2026-01-01T00:00:00.000000+00:00')
    {
        $this->now = $now instanceof DateTimeImmutable ? $now : new DateTimeImmutable($now, new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function set(DateTimeImmutable $now): void
    {
        $this->now = $now;
    }

    /** @param int $seconds may be negative */
    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify(sprintf('%+d seconds', $seconds));
    }
}
