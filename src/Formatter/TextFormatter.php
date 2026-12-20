<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Formatter;

use GouveaTech\Logging\Contract\FormatterInterface;
use GouveaTech\Logging\Internal\Json;
use GouveaTech\Logging\LogRecord;

/**
 * One human readable line per record:
 * `[2026-01-01T00:00:00.000000+00:00] channel.LEVEL: message {"context"} {"extra"}`
 *
 * Line breaks and other control characters in the message are written as visible escapes (\n, \r, \x1B,
 * \u{2028}), so a message can never forge a second log line. Empty context and extra are omitted.
 */
final class TextFormatter implements FormatterInterface
{
    public function format(LogRecord $record): string
    {
        $line = sprintf(
            '[%s] %s.%s: %s',
            $record->datetime->format('Y-m-d\TH:i:s.uP'),
            self::escape($record->channel),
            strtoupper($record->level->psr()),
            self::escape($record->message),
        );
        if ($record->context !== []) {
            $line .= ' ' . Json::encode($record->context);
        }
        if ($record->extra !== []) {
            $line .= ' ' . Json::encode($record->extra);
        }

        return $line . "\n";
    }

    /** Escapes control characters, line separators and bidirectional overrides. */
    public static function escape(string $text): string
    {
        if (preg_match('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9\xAA-\xAE]|\xE2\x81[\xA6-\xA9]/', $text) !== 1) {
            return $text;
        }

        return preg_replace_callback(
            '/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9\xAA-\xAE]|\xE2\x81[\xA6-\xA9]/',
            static function (array $match): string {
                return match ($match[0]) {
                    "\n" => '\\n',
                    "\r" => '\\r',
                    "\t" => '\\t',
                    default => strlen($match[0]) === 1
                        ? sprintf('\\x%02X', ord($match[0]))
                        : sprintf('\\u{%X}', self::codePoint($match[0])),
                };
            },
            $text,
        ) ?? '[unprintable]';
    }

    private static function codePoint(string $bytes): int
    {
        if (strlen($bytes) === 2) {
            return ((ord($bytes[0]) & 0x1F) << 6) | (ord($bytes[1]) & 0x3F);
        }

        return ((ord($bytes[0]) & 0x0F) << 12) | ((ord($bytes[1]) & 0x3F) << 6) | (ord($bytes[2]) & 0x3F);
    }
}
