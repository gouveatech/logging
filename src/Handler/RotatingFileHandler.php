<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Handler;

use GouveaTech\Logging\Contract\FormatterInterface;
use GouveaTech\Logging\Internal\LogFile;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogRecord;
use InvalidArgumentException;

/**
 * Size-based rotation: when the next line would push the file past `maxBytes`, the file becomes `name.1`
 * (older generations shift to `.2`, `.3`, ...) and writing continues in a fresh `name`. At most `maxFiles`
 * rotated generations are kept, optionally also dropped after `maxAgeSeconds`.
 *
 * Rotation copies then truncates under the write lock, so it is safe with several processes writing the file.
 * Tools that tail the file see a truncation, not a rename (like logrotate's copytruncate).
 */
final class RotatingFileHandler extends AbstractHandler
{
    private readonly LogFile $file;

    public function __construct(
        LogDirectory $directory,
        string $fileName,
        int $maxBytes = 10_485_760,
        int $maxFiles = 5,
        ?int $maxAgeSeconds = null,
        Level $level = Level::Debug,
        ?FormatterInterface $formatter = null,
        int $fileMode = 0640,
    ) {
        if ($maxBytes < 1024 || $maxFiles < 1 || $maxFiles > 1000 || ($maxAgeSeconds !== null && $maxAgeSeconds < 1)) {
            throw new InvalidArgumentException('maxBytes must be at least 1024, maxFiles between 1 and 1000, maxAgeSeconds positive.');
        }
        parent::__construct($level, $formatter);
        $this->file = new LogFile($directory->file($fileName), $fileMode, $maxBytes, $maxFiles, $maxAgeSeconds);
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
