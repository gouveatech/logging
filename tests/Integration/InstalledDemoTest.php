<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests\Integration;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class InstalledDemoTest extends TestCase
{
    public function testDemoFindsTheConsumerAutoloaderFromAVendorPackageLayout(): void
    {
        $temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-logging-installed-demo-' . bin2hex(random_bytes(6));
        $installedExample = $temporaryDirectory . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'gouveatech' . DIRECTORY_SEPARATOR . 'logging' . DIRECTORY_SEPARATOR . 'examples' . DIRECTORY_SEPARATOR . 'demo.php';

        try {
            $this->assertTrue(mkdir(dirname($installedExample), 0700, true));

            $packageRoot = dirname(__DIR__, 2);
            $this->assertTrue(copy($packageRoot . DIRECTORY_SEPARATOR . 'examples' . DIRECTORY_SEPARATOR . 'demo.php', $installedExample));

            $consumerAutoloader = $temporaryDirectory . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
            $autoloadContents = "<?php\ndeclare(strict_types=1);\nrequire " . var_export($packageRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php', true) . ";\n";
            $this->assertNotFalse(file_put_contents($consumerAutoloader, $autoloadContents));

            $pipes = [];
            $process = proc_open([PHP_BINARY, $installedExample], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $temporaryDirectory);
            if (!is_resource($process)) {
                $this->fail('Could not start the installed demo process.');
            }

            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            $this->assertSame(0, proc_close($process), (string) $stderr);
            $this->assertStringContainsString('Logging demo passed', (string) $stdout);
        } finally {
            $this->removeDirectory($temporaryDirectory);
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($directory);
    }
}
