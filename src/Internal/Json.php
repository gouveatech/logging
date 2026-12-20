<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Internal;

use JsonException;

/** @internal */
final class Json
{
    private function __construct()
    {
    }

    /** Encodes a value on a single line; returns null when it cannot be encoded (for example, too deep). */
    public static function tryEncode(mixed $value): ?string
    {
        try {
            return json_encode(
                $value,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            return null;
        }
    }

    /** Like {@see self::tryEncode()} but substitutes a marker so the output is always valid JSON. */
    public static function encode(mixed $value): string
    {
        return self::tryEncode($value) ?? '{"log_error":"value could not be encoded"}';
    }
}
