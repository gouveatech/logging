<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Handler;

use Closure;
use GouveaTech\Logging\Contract\HandlerInterface;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogRecord;
use InvalidArgumentException;

/**
 * Sends to another handler only the records inside a level band (for example warnings and errors but not
 * critical ones) and, optionally, only those accepted by a predicate.
 */
final class FilterHandler implements HandlerInterface
{
    /** @param (Closure(LogRecord): bool)|null $predicate */
    public function __construct(
        private readonly HandlerInterface $inner,
        private readonly Level $minimum = Level::Debug,
        private readonly ?Level $maximum = null,
        private readonly ?Closure $predicate = null,
    ) {
        if ($maximum !== null && $maximum->value < $minimum->value) {
            throw new InvalidArgumentException('The maximum level must not be below the minimum level.');
        }
    }

    public function isHandling(Level $level): bool
    {
        return $level->value >= $this->minimum->value
            && ($this->maximum === null || $level->value <= $this->maximum->value)
            && $this->inner->isHandling($level);
    }

    public function handle(LogRecord $record): void
    {
        if (!$this->isHandling($record->level)) {
            return;
        }
        if ($this->predicate !== null && ($this->predicate)($record) !== true) {
            return;
        }
        $this->inner->handle($record);
    }

    public function close(): void
    {
        $this->inner->close();
    }
}
