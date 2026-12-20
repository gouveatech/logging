<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Handler;

use GouveaTech\Logging\Contract\FormatterInterface;
use GouveaTech\Logging\Internal\StreamWriter;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogRecord;
use InvalidArgumentException;
use RuntimeException;

/** Writes to a stream you opened. The stream stays yours: close() never closes it. */
final class StreamHandler extends AbstractHandler
{
    /** @var resource */
    private $stream;

    /** @param resource $stream an open, writable stream */
    public function __construct($stream, Level $level = Level::Debug, ?FormatterInterface $formatter = null)
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException('StreamHandler needs an open stream resource.');
        }
        parent::__construct($level, $formatter);
        $this->stream = $stream;
    }

    protected function write(string $line, LogRecord $record): void
    {
        if (!is_resource($this->stream)) {
            throw new RuntimeException('The log stream is closed.');
        }
        StreamWriter::writeAll($this->stream, $line);
    }
}
