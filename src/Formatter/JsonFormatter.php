<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Formatter;

use GouveaTech\Logging\Contract\FormatterInterface;
use GouveaTech\Logging\Internal\Json;
use GouveaTech\Logging\LogRecord;

/**
 * One JSON object per line (JSON Lines):
 * `{"timestamp":"...","channel":"app","level":"error","level_value":400,"message":"...","context":{},"extra":{}}`
 *
 * json_encode escapes every control character, so a record cannot span lines. If encoding still fails the
 * formatter emits a minimal valid object flagged with "log_error" (message and metadata kept, structured data dropped) rather than losing the record.
 */
final class JsonFormatter implements FormatterInterface
{
    public function format(LogRecord $record): string
    {
        $payload = [
            'timestamp' => $record->datetime->format('Y-m-d\TH:i:s.uP'),
            'channel' => $record->channel,
            'level' => $record->level->psr(),
            'level_value' => $record->level->value,
            'message' => $record->message,
        ];

        $encoded = Json::tryEncode($payload + ['context' => (object) $record->context, 'extra' => (object) $record->extra]);
        if ($encoded === null) {
            // Keep the record's identity and message; only the unencodable structured part is dropped.
            $encoded = Json::encode($payload + ['context' => (object) [], 'extra' => (object) [], 'log_error' => 'context or extra could not be encoded']);
        }

        return $encoded . "\n";
    }
}
