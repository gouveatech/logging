<?php

declare(strict_types=1);

namespace GouveaTech\Logging;

use DateTimeImmutable;

/**
 * An immutable log record as seen by processors and handlers.
 *
 * Records produced by {@see Logger} reach handlers already interpolated, redacted, size-limited and made of
 * JSON-safe values only (null, bool, int, float, string and arrays of those).
 */
final class LogRecord
{
    /**
     * @param array<array-key, mixed> $context values supplied by the call site
     * @param array<array-key, mixed> $extra   values added by processors and by the logger scope
     */
    public function __construct(
        public readonly DateTimeImmutable $datetime,
        public readonly string $channel,
        public readonly Level $level,
        public readonly string $message,
        public readonly array $context = [],
        public readonly array $extra = [],
    ) {
    }

    /** @param array<array-key, mixed> $extra */
    public function withExtra(array $extra): self
    {
        return new self($this->datetime, $this->channel, $this->level, $this->message, $this->context, $extra);
    }

    /** @param array<array-key, mixed> $context */
    public function withContext(array $context): self
    {
        return new self($this->datetime, $this->channel, $this->level, $this->message, $context, $this->extra);
    }

    public function withMessage(string $message): self
    {
        return new self($this->datetime, $this->channel, $this->level, $message, $this->context, $this->extra);
    }
}
