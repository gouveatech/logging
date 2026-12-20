<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Processor;

use GouveaTech\Logging\Contract\ProcessorInterface;
use GouveaTech\Logging\LogRecord;

/** Adds fixed fields (service name, environment, release) to "extra" without overriding existing keys. */
final class StaticFieldsProcessor implements ProcessorInterface
{
    /** @param array<string, string|int|float|bool|null> $fields */
    public function __construct(private readonly array $fields)
    {
    }

    public function process(LogRecord $record): LogRecord
    {
        return $record->withExtra($record->extra + $this->fields);
    }
}
