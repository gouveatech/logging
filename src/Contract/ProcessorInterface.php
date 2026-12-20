<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Contract;

use GouveaTech\Logging\LogRecord;

/**
 * Enriches a record before redaction. Processors run before the redactor, so whatever they add is redacted
 * too, and they must be free of shared mutable state so concurrent requests cannot see each other's data.
 */
interface ProcessorInterface
{
    public function process(LogRecord $record): LogRecord;
}
