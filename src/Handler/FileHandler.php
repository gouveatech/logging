<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Handler;

use GouveaTech\Logging\Contract\FormatterInterface;
use GouveaTech\Logging\Internal\LogFile;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogRecord;

/** Appends to one file inside a {@see LogDirectory}. See {@see LogFile} for the locking and link guarantees. */
final class FileHandler extends AbstractHandler
{
    private readonly LogFile $file;

    /** @param int $fileMode permissions for a newly created file on POSIX systems (ignored on Windows) */
    public function __construct(
        LogDirectory $directory,
        string $fileName,
        Level $level = Level::Debug,
        ?FormatterInterface $formatter = null,
        int $fileMode = 0640,
    ) {
        parent::__construct($level, $formatter);
        $this->file = new LogFile($directory->file($fileName), $fileMode);
    }

    public function path(): string
    {
        return $this->file->path();
    }

    public function close(): void
    {
        $this->file->close();
    }

    protected function write(string $line, LogRecord $record): void
    {
        $this->file->append($line, $record->datetime->getTimestamp());
    }
}
