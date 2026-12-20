<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Handler;

use GouveaTech\Logging\Contract\FormatterInterface;
use GouveaTech\Logging\Internal\LogFile;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogRecord;
use InvalidArgumentException;

/**
 * One file per UTC day, named `prefix-YYYY-MM-DD.log`, chosen from the record's own timestamp (so an injected
 * clock makes it deterministic). Retention is enforced whenever a new day's file is opened: files of this
 * handler older than `retentionDays` days are deleted, and so are those beyond the newest `maxFiles`.
 * Only names matching the exact pattern of this handler are ever considered, and links are never followed.
 */
final class DailyFileHandler extends AbstractHandler
{
    private ?LogFile $file = null;
    private ?string $day = null;

    public function __construct(
        private readonly LogDirectory $directory,
        private readonly string $prefix,
        private readonly int $retentionDays = 14,
        private readonly ?int $maxFiles = null,
        Level $level = Level::Debug,
        ?FormatterInterface $formatter = null,
        private readonly int $fileMode = 0640,
    ) {
        if ($retentionDays < 1 || ($maxFiles !== null && $maxFiles < 1)) {
            throw new InvalidArgumentException('retentionDays and maxFiles must be positive.');
        }
        LogDirectory::assertName($prefix . '-0000-00-00.log');
        if (str_ends_with($prefix, '.') || str_contains($prefix, '/') || str_contains($prefix, '\\')) {
            throw new InvalidArgumentException('The prefix must be a plain file name fragment.');
        }
        parent::__construct($level, $formatter);
    }

    /** Path of the file a record at this time would be written to. */
    public function pathFor(\DateTimeInterface $time): string
    {
        return $this->directory->file($this->prefix . '-' . self::dayOf($time) . '.log');
    }

    public function close(): void
    {
        $this->file?->close();
        $this->file = null;
        $this->day = null;
    }

    protected function write(string $line, LogRecord $record): void
    {
        $day = self::dayOf($record->datetime);
        if ($this->file === null || $this->day !== $day) {
            $this->file?->close();
            $this->file = new LogFile($this->pathFor($record->datetime), $this->fileMode);
            $this->day = $day;
            $this->prune($day);
        }
        $this->file->append($line, $record->datetime->getTimestamp());
    }

    private static function dayOf(\DateTimeInterface $time): string
    {
        return \DateTimeImmutable::createFromInterface($time)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
    }

    private function prune(string $today): void
    {
        $entries = @scandir($this->directory->path);
        if ($entries === false) {
            return;
        }
        $pattern = '/^' . preg_quote($this->prefix, '/') . '-(\d{4}-\d{2}-\d{2})\.log$/D';
        $days = [];
        foreach ($entries as $entry) {
            if (preg_match($pattern, $entry, $match) === 1) {
                $days[$entry] = $match[1];
            }
        }
        arsort($days, SORT_STRING); // newest first

        $oldestKept = (new \DateTimeImmutable($today, new \DateTimeZone('UTC')))
            ->modify(sprintf('-%d days', $this->retentionDays - 1))->format('Y-m-d');
        $position = 1; // today's file always counts as one of the kept files
        foreach ($days as $name => $day) {
            if ($day === $today) {
                continue;
            }
            ++$position;
            $expired = $day < $oldestKept || ($this->maxFiles !== null && $position > $this->maxFiles);
            $path = $this->directory->path . DIRECTORY_SEPARATOR . $name;
            if ($expired && is_file($path) && !is_link($path)) {
                @unlink($path);
            }
        }
    }
}
