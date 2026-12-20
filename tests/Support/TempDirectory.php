<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests\Support;

/** Creates an isolated temporary directory and removes it, links included, on tearDown. */
trait TempDirectory
{
    private string $tmp = '';

    protected function makeTemp(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-logging-' . bin2hex(random_bytes(6));
        mkdir($path, 0700, true);

        return $this->tmp = (string) realpath($path);
    }

    protected function removeTemp(): void
    {
        if ($this->tmp === '' || !is_dir($this->tmp)) {
            return;
        }
        foreach (scandir($this->tmp) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $this->tmp . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && !is_link($path)) {
                @rmdir($path);
            } else {
                @unlink($path);
                if (is_link($path) || file_exists($path)) {
                    @rmdir($path);
                }
            }
        }
        @rmdir($this->tmp);
        $this->tmp = '';
    }

    /** @return list<string> lines of a file, or an empty list when it does not exist */
    protected function lines(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $content = (string) file_get_contents($path);

        return $content === '' ? [] : explode("\n", rtrim($content, "\n"));
    }
}
