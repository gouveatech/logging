<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Contract;

use GouveaTech\Logging\LogRecord;

/**
 * Enriches or transforms message, context and extra before redaction. The logger preserves the original channel,
 * severity and timestamp returned from its own clock, then reapplies trusted scope fields. Processors run before
 * redaction, so whatever they add is redacted too, and they must be free of shared mutable state so concurrent
 * requests cannot see each other's data.
 */
interface ProcessorInterface
{
    public function process(LogRecord $record): LogRecord;
}
