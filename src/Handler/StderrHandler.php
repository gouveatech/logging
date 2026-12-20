<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Handler;

use GouveaTech\Logging\Internal\StreamWriter;
use GouveaTech\Logging\LogRecord;
use RuntimeException;

/**
 * Writes to the process error stream (container and systemd friendly). The stream is opened on first use and
 * reopened if closed, so the handler survives fork-style worker restarts.
 */
final class StderrHandler extends AbstractHandler
{
    /** @var resource|null */
    private $stream = null;

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }

    protected function write(string $line, LogRecord $record): void
    {
        if (!is_resource($this->stream)) {
            $opened = @fopen('php://stderr', 'ab');
            if ($opened === false) {
                throw new RuntimeException('Unable to open the error stream.');
            }
            $this->stream = $opened;
        }
        StreamWriter::writeAll($this->stream, $line);
    }
}
