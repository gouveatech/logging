<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Internal;

use RuntimeException;

/** @internal */
final class StreamWriter
{
    private function __construct()
    {
    }

    /**
     * Writes the whole string, retrying partial writes.
     *
     * @param resource $stream
     *
     * @throws RuntimeException when the stream refuses data
     */
    public static function writeAll($stream, string $data): void
    {
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $count = @fwrite($stream, $written === 0 ? $data : substr($data, $written));
            if ($count === false || $count === 0) {
                throw new RuntimeException('Unable to write to the log stream.');
            }
            $written += $count;
        }
    }
}
