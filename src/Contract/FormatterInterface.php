<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Contract;

use GouveaTech\Logging\LogRecord;

interface FormatterInterface
{
    /** Returns exactly one line terminated by "\n". The output must never contain another line break. */
    public function format(LogRecord $record): string;
}
