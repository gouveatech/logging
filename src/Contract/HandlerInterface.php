<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Contract;

use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogRecord;

/**
 * A destination for log records. Handlers are independent: one handler failing never prevents another from
 * receiving the same record. The record is already redacted when it reaches a handler.
 */
interface HandlerInterface
{
    /** Cheap pre-check used to skip all record preparation when no handler would accept the level. */
    public function isHandling(Level $level): bool;

    /** @throws \Throwable when the record cannot be delivered; the logger applies the failure policy */
    public function handle(LogRecord $record): void;

    /** Releases resources (file handles). A closed handler may be reopened lazily by the next record. */
    public function close(): void;
}
