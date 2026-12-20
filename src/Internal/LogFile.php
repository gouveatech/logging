<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Internal;

use RuntimeException;
use InvalidArgumentException;

/**
 * @internal An append-only log file with an exclusive lock around every write and optional size rotation.
 *
 * Safety properties:
 *  - A symbolic link in place of the log file is refused, before and after opening (the opened handle must be
 *    the same file lstat() sees), and the directory must still resolve to the canonical path chosen at
 *    configuration time (a directory swapped for a link is refused whenever the file is (re)opened).
 *  - Every write holds flock(LOCK_EX), so concurrent processes and handlers never interleave lines.
 *  - Rotation runs under the same lock and copies then truncates, so it works while other processes keep the
 *    file open and on Windows, where an open file cannot be renamed. A failed copy never truncates the file.
 *  - Rotated generations are created with fopen(..., 'x'), which never follows or overwrites a link.
 */
final class LogFile
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(
        private readonly string $path,
        private readonly int $fileMode = 0640,
        private readonly ?int $maxBytes = null,
        private readonly int $maxFiles = 5,
        private readonly ?int $maxAgeSeconds = null,
    ) {
        if (
            PHP_OS_FAMILY !== 'Windows'
            && ($fileMode < 0 || $fileMode > 0777 || ($fileMode & 0111) !== 0 || ($fileMode & 0600) !== 0600)
        ) {
            throw new InvalidArgumentException('POSIX log file modes must be between 0600 and 0666 without execute bits.');
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    public function append(string $line, int $now): void
    {
        $handle = $this->handle ?? $this->open();
        $stat = fstat($handle);
        if ($stat !== false && $stat['nlink'] === 0) {
            $this->close(); // the file was deleted underneath us
            $handle = $this->open();
        }

        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Unable to lock the log file.');
        }
        try {
            if ($this->maxBytes !== null) {
                $size = fstat($handle)['size'] ?? 0;
                if ($size > 0 && $size + strlen($line) > $this->maxBytes) {
                    $this->rotate($handle, $now);
                }
            }
            StreamWriter::writeAll($handle, $line);
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
        }
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
    }

    /** @return resource */
    private function open()
    {
        $directory = dirname($this->path);
        if (realpath($directory) !== $directory) {
            // The canonical directory chosen at configuration time is no longer where it points.
            throw new RuntimeException('The log directory was replaced or moved; refusing to write.');
        }
        if (is_link($this->path)) {
            throw new RuntimeException('The log file is a symbolic link; refusing to write through it.');
        }
        // Exclusive creation lets us apply the configured mode in the kernel at creation time. Existing files are
        // opened without chmod: changing permissions by pathname on every open races with concurrent rotation.
        $handle = PHP_OS_FAMILY === 'Windows'
            ? @fopen($this->path, 'a+b')
            : $this->openWithPrivateUmask($this->path, 'x+b');
        if ($handle === false && PHP_OS_FAMILY !== 'Windows') {
            $handle = @fopen($this->path, 'a+b');
        }
        if ($handle === false) {
            throw new RuntimeException('Unable to open the log file.');
        }

        $link = @lstat($this->path);
        $file = fstat($handle);
        if (
            $link === false || $file === false
            || ($link['mode'] & 0170000) === 0120000
            || ($link['ino'] !== 0 && ($link['ino'] !== $file['ino'] || $link['dev'] !== $file['dev']))
        ) {
            fclose($handle);
            throw new RuntimeException('The opened log file is not the expected regular file.');
        }

        return $this->handle = $handle;
    }

    /** @return resource|false */
    private function openWithPrivateUmask(string $path, string $mode)
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return @fopen($path, $mode);
        }

        // fopen creates regular files as 0666 & ~umask. Make that exactly the configured non-executable mode
        // instead of briefly creating a broader file and tightening it later by pathname.
        $previousUmask = umask(0666 & ~$this->fileMode);
        try {
            return @fopen($path, $mode);
        } finally {
            umask($previousUmask);
        }
    }

    /** @param resource $handle held under LOCK_EX */
    private function rotate($handle, int $now): void
    {
        fflush($handle);
        $size = fstat($handle)['size'] ?? 0;

        $oldest = $this->path . '.' . $this->maxFiles;
        if (is_link($oldest) || file_exists($oldest)) {
            if (!@unlink($oldest)) {
                throw new RuntimeException('Unable to remove the oldest rotated log file.');
            }
        }
        for ($i = $this->maxFiles - 1; $i >= 1; --$i) {
            $from = $this->path . '.' . $i;
            if ((is_link($from) || file_exists($from)) && !@rename($from, $this->path . '.' . ($i + 1))) {
                throw new RuntimeException('Unable to shift a rotated log file.');
            }
        }

        $target = $this->path . '.1';
        $copy = $this->openWithPrivateUmask($target, 'xb');
        if ($copy === false) {
            throw new RuntimeException('Unable to create the rotated log file.');
        }
        try {
            if (fseek($handle, 0) !== 0 || stream_copy_to_stream($handle, $copy) !== $size || !fflush($copy)) {
                throw new RuntimeException('Unable to copy the log file during rotation.');
            }
        } finally {
            fclose($copy);
        }
        if (!ftruncate($handle, 0)) {
            throw new RuntimeException('Unable to truncate the log file after rotation.');
        }
        fseek($handle, 0);

        if ($this->maxAgeSeconds !== null) {
            for ($i = 1; $i <= $this->maxFiles; ++$i) {
                $old = $this->path . '.' . $i;
                $time = is_file($old) && !is_link($old) ? @filemtime($old) : false;
                if ($time !== false && $now - $time > $this->maxAgeSeconds) {
                    @unlink($old);
                }
            }
        }
    }
}
