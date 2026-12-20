<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Handler;

use GouveaTech\Logging\Exception\InvalidLogPathException;

/**
 * A validated, canonical directory that file handlers write into.
 *
 * Handlers accept only file *names* inside it, never paths, so a name can never traverse out of the directory.
 * The directory must be absolute and free of ".." segments; it is resolved with realpath() once, so later
 * operations use the canonical location. It must not be writable by untrusted users (see THREAT-MODEL.md).
 */
final class LogDirectory
{
    private function __construct(public readonly string $path)
    {
    }

    /**
     * @param bool $create create the directory (recursively, with $mode) when it does not exist
     *
     * @throws InvalidLogPathException
     */
    public static function at(string $path, bool $create = false, int $mode = 0750): self
    {
        if ($path === '' || str_contains($path, "\0") || !self::isAbsolute($path)) {
            throw new InvalidLogPathException('The log directory must be a non-empty absolute path.');
        }
        foreach (preg_split('#[\\\\/]+#', $path) ?: [] as $segment) {
            if ($segment === '..') {
                throw new InvalidLogPathException('The log directory must not contain ".." segments.');
            }
        }
        if (!is_dir($path)) {
            if (!$create || (!@mkdir($path, $mode, true) && !is_dir($path))) {
                throw new InvalidLogPathException('The log directory does not exist and could not be created.');
            }
        }
        $real = realpath($path);
        if ($real === false || !is_dir($real) || !is_writable($real)) {
            throw new InvalidLogPathException('The log directory is not a writable directory.');
        }

        return new self(rtrim($real, '\\/'));
    }

    /**
     * Validates a file name and returns its full path. Letters, digits, dots, underscores and hyphens; it must
     * start with a letter or digit, must not end with a dot, contain "..", or be a Windows reserved device name.
     *
     * @throws InvalidLogPathException
     */
    public function file(string $name): string
    {
        self::assertName($name);

        return $this->path . DIRECTORY_SEPARATOR . $name;
    }

    /** @throws InvalidLogPathException */
    public static function assertName(string $name): void
    {
        if (
            preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-]{0,127}$/D', $name) !== 1
            || str_contains($name, '..')
            || str_ends_with($name, '.')
            || preg_match('/^(con|prn|aux|nul|com[0-9]|lpt[0-9])(\..*)?$/i', $name) === 1
        ) {
            throw new InvalidLogPathException('The log file name is not a safe plain file name.');
        }
    }

    private static function isAbsolute(string $path): bool
    {
        return $path[0] === '/' || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1 || str_starts_with($path, '\\\\');
    }
}
