<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests\Handler;

use DateTimeImmutable;
use GouveaTech\Logging\Clock\FixedClock;
use GouveaTech\Logging\Exception\InvalidLogPathException;
use GouveaTech\Logging\Failure\CollectingFailureReporter;
use GouveaTech\Logging\Failure\FailurePolicy;
use GouveaTech\Logging\Formatter\JsonFormatter;
use GouveaTech\Logging\Handler\DailyFileHandler;
use GouveaTech\Logging\Handler\FileHandler;
use GouveaTech\Logging\Handler\LogDirectory;
use GouveaTech\Logging\Handler\RotatingFileHandler;
use GouveaTech\Logging\Handler\StderrHandler;
use GouveaTech\Logging\Handler\StreamHandler;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\Logger;
use GouveaTech\Logging\LogRecord;
use GouveaTech\Logging\Tests\Support\MultiLineFormatter;
use GouveaTech\Logging\Tests\Support\TempDirectory;
use GouveaTech\Logging\Tests\Support\UnterminatedFormatter;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use GouveaTech\Logging\Tests\Support\Reads;
use PHPUnit\Framework\TestCase;

final class FileHandlerTest extends TestCase
{
    use TempDirectory;
    use Reads;

    protected function setUp(): void
    {
        $this->makeTemp();
    }

    protected function tearDown(): void
    {
        $this->removeTemp();
    }

    public function testItAppendsFormattedLinesAndCreatesTheFile(): void
    {
        $clock = new FixedClock('2026-12-19T10:00:00+00:00');
        $handler = new FileHandler(LogDirectory::at($this->tmp), 'app.log');
        $logger = new Logger('app', [$handler], clock: $clock);

        $logger->info('first');
        $logger->error('second {n}', ['n' => 2]);
        $logger->close();

        $this->assertSame([
            '[2026-12-19T10:00:00.000000+00:00] app.INFO: first',
            '[2026-12-19T10:00:00.000000+00:00] app.ERROR: second 2 {"n":2}',
        ], $this->lines($this->tmp . DIRECTORY_SEPARATOR . 'app.log'));
    }

    public function testNewFilesGetRestrictivePermissionsOnPosix(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX permission bits do not apply on Windows.');
        }
        $previousUmask = umask(0);
        try {
            $handler = new FileHandler(LogDirectory::at($this->tmp), 'perm.log');
            $handler->handle(new LogRecord(new DateTimeImmutable(), 'a', Level::Info, 'x'));
            $handler->close();
            $restoredUmask = umask();
            umask($restoredUmask);
            $this->assertSame(0, $restoredUmask, 'the handler restores the process umask');
        } finally {
            umask($previousUmask);
        }

        clearstatcache(true);
        $this->assertSame('0640', substr(sprintf('%o', fileperms($this->tmp . '/perm.log')), -4));
    }

    public function testPosixFileModeRejectsUnreadableOrExecutableLogModes(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX permission bits do not apply on Windows.');
        }

        $this->expectException(InvalidArgumentException::class);
        new FileHandler(LogDirectory::at($this->tmp), 'invalid-mode.log', fileMode: 0740);
    }

    public function testNewDirectoriesAreCreatedWithTheRequestedMode(): void
    {
        $directory = LogDirectory::at($this->tmp . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b', create: true, mode: 0750);

        $this->assertDirectoryExists($directory->path);
        $this->assertSame((string) realpath($this->tmp . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b'), $directory->path);
    }

    /** @return iterable<string, array{string}> */
    public static function badDirectories(): iterable
    {
        yield 'empty' => [''];
        yield 'relative' => ['logs'];
        yield 'dot relative' => ['./logs'];
        yield 'nul byte' => ["/tmp/a\0b"];
        yield 'traversal' => ['/var/log/../etc'];
        yield 'windows traversal' => ['C:\\logs\\..\\Windows'];
        yield 'missing' => ['/definitely/not/here/' . 'x'];
    }

    #[DataProvider('badDirectories')]
    public function testUnsafeDirectoriesAreRejected(string $path): void
    {
        $this->expectException(InvalidLogPathException::class);
        LogDirectory::at($path);
    }

    /** @return iterable<string, array{string}> */
    public static function badFileNames(): iterable
    {
        yield 'parent' => ['../evil.log'];
        yield 'nested' => ['sub/app.log'];
        yield 'backslash' => ['sub\\app.log'];
        yield 'absolute' => ['/etc/passwd'];
        yield 'drive' => ['C:evil.log'];
        yield 'dots' => ['..'];
        yield 'embedded dots' => ['a..b.log'];
        yield 'leading dot' => ['.hidden'];
        yield 'trailing dot' => ['app.'];
        yield 'empty' => [''];
        yield 'space' => ['my app.log'];
        yield 'newline' => ["app.log\n"];
        yield 'nul' => ["app\0.log"];
        yield 'device' => ['con'];
        yield 'device with ext' => ['NUL.log'];
        yield 'stream wrapper' => ['php://stderr'];
        yield 'too long' => [str_repeat('a', 129)];
    }

    #[DataProvider('badFileNames')]
    public function testUnsafeFileNamesAreRejected(string $name): void
    {
        $directory = LogDirectory::at($this->tmp);

        $this->expectException(InvalidLogPathException::class);
        new FileHandler($directory, $name);
    }

    public function testTheCanonicalDirectoryIsWhatWritesUse(): void
    {
        $directory = LogDirectory::at($this->tmp);
        $handler = new FileHandler($directory, 'x.log');

        $this->assertSame($directory->path . DIRECTORY_SEPARATOR . 'x.log', $handler->path());
    }

    public function testASymlinkInPlaceOfTheLogFileIsRefusedAndTheTargetUntouched(): void
    {
        $target = $this->tmp . DIRECTORY_SEPARATOR . 'victim.txt';
        file_put_contents($target, "precious\n");
        $link = $this->tmp . DIRECTORY_SEPARATOR . 'app.log';
        if (!@symlink($target, $link)) {
            $this->markTestSkipped('Symbolic links cannot be created in this environment.');
        }

        $reporter = new CollectingFailureReporter();
        $logger = new Logger('app', [new FileHandler(LogDirectory::at($this->tmp), 'app.log')], reporter: $reporter);
        $logger->error('attack');

        $this->assertSame("precious\n", file_get_contents($target));
        $this->assertCount(1, $reporter->failures());
        $this->assertSame('details omitted for confidentiality', $reporter->failures()[0]->reason);
    }

    public function testADanglingSymlinkIsNotFollowedToCreateItsTarget(): void
    {
        $target = $this->tmp . DIRECTORY_SEPARATOR . 'not-yet.txt';
        $link = $this->tmp . DIRECTORY_SEPARATOR . 'dangling.log';
        if (!@symlink($target, $link)) {
            $this->markTestSkipped('Symbolic links cannot be created in this environment.');
        }

        $logger = new Logger('app', [new FileHandler(LogDirectory::at($this->tmp), 'dangling.log')], reporter: new CollectingFailureReporter());
        $logger->error('attack');

        $this->assertFileDoesNotExist($target);
    }

    public function testASymlinkedRotationGenerationIsNeverFollowed(): void
    {
        $victim = $this->tmp . DIRECTORY_SEPARATOR . 'victim.txt';
        file_put_contents($victim, "precious\n");
        if (!@symlink($victim, $this->tmp . DIRECTORY_SEPARATOR . 'app.log.1')) {
            $this->markTestSkipped('Symbolic links cannot be created in this environment.');
        }

        $reporter = new CollectingFailureReporter();
        $handler = new RotatingFileHandler(LogDirectory::at($this->tmp), 'app.log', maxBytes: 1024, maxFiles: 3);
        $logger = new Logger('app', [$handler], reporter: $reporter);
        for ($i = 0; $i < 30; ++$i) {
            $logger->info(str_repeat('y', 100));
        }

        $this->assertSame("precious\n", file_get_contents($victim));
        $this->assertFalse(is_link($this->tmp . DIRECTORY_SEPARATOR . 'app.log.1'), 'the link itself was rotated away, not written through');
        $this->assertSame([], $reporter->failures());
    }

    public function testADirectorySwappedForALinkAfterConfigurationIsRefused(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Directory symbolic links need elevated rights on Windows.');
        }
        $real = $this->tmp . '/real';
        $elsewhere = $this->tmp . '/elsewhere';
        mkdir($real);
        mkdir($elsewhere);
        $handler = new FileHandler(LogDirectory::at($real), 'app.log');

        rename($real, $this->tmp . '/moved');
        symlink($elsewhere, $real);
        $reporter = new CollectingFailureReporter();
        (new Logger('app', [$handler], reporter: $reporter))->error('x');

        $this->assertSame([], glob($elsewhere . '/*') ?: []);
        $this->assertCount(1, $reporter->failures());
        $this->assertSame('details omitted for confidentiality', $reporter->failures()[0]->reason);
        unlink($real);
    }

    public function testDeletingTheFileWhileOpenRecreatesIt(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('An open file cannot be deleted on Windows.');
        }
        $path = $this->tmp . '/gone.log';
        $handler = new FileHandler(LogDirectory::at($this->tmp), 'gone.log');
        $record = new LogRecord(new DateTimeImmutable(), 'a', Level::Info, 'one');
        $handler->handle($record);
        unlink($path);
        $handler->handle($record->withMessage('two'));
        $handler->close();

        $this->assertCount(1, $this->lines($path));
        $this->assertStringContainsString('two', $this->lines($path)[0]);
    }

    public function testAClosedHandlerReopensOnTheNextRecord(): void
    {
        $handler = new FileHandler(LogDirectory::at($this->tmp), 'reopen.log');
        $record = new LogRecord(new DateTimeImmutable(), 'a', Level::Info, 'm');
        $handler->handle($record);
        $handler->close();
        $handler->handle($record);
        $handler->close();

        $this->assertCount(2, $this->lines($this->tmp . DIRECTORY_SEPARATOR . 'reopen.log'));
    }

    public function testADirectoryWhereTheFileShouldBeIsAReportedFailure(): void
    {
        mkdir($this->tmp . DIRECTORY_SEPARATOR . 'blocked.log');
        $reporter = new CollectingFailureReporter();
        $logger = new Logger('app', [new FileHandler(LogDirectory::at($this->tmp), 'blocked.log')], reporter: $reporter);

        $logger->error('x');

        $this->assertCount(1, $reporter->failures());
        $this->assertSame('RuntimeException', $reporter->failures()[0]->exceptionClass);
    }

    public function testFailurePolicyThrowSurfacesAnUnwritableTarget(): void
    {
        mkdir($this->tmp . DIRECTORY_SEPARATOR . 'blocked.log');
        $logger = new Logger('app', [new FileHandler(LogDirectory::at($this->tmp), 'blocked.log')], failurePolicy: FailurePolicy::Throw);

        $this->expectException(\GouveaTech\Logging\Exception\LoggingException::class);
        $logger->error('x');
    }

    public function testFormattersMayNotSpanLines(): void
    {
        $reporter = new CollectingFailureReporter();
        $path = $this->tmp . DIRECTORY_SEPARATOR . 'multi.log';
        $logger = new Logger('app', [
            new FileHandler(LogDirectory::at($this->tmp), 'multi.log', formatter: new MultiLineFormatter()),
            new FileHandler(LogDirectory::at($this->tmp), 'open.log', formatter: new UnterminatedFormatter()),
        ], reporter: $reporter);

        $logger->info('x');

        $this->assertCount(2, $reporter->failures());
        $this->assertFileDoesNotExist($path);
        $this->assertFileDoesNotExist($this->tmp . DIRECTORY_SEPARATOR . 'open.log');
    }

    public function testRotationKeepsEveryLineAndHonoursMaxFiles(): void
    {
        $handler = new RotatingFileHandler(LogDirectory::at($this->tmp), 'rot.log', maxBytes: 2048, maxFiles: 3, formatter: new JsonFormatter());
        $logger = new Logger('app', [$handler], failurePolicy: FailurePolicy::Throw);

        for ($i = 1; $i <= 40; ++$i) {
            $logger->info('line {i} ' . str_repeat('z', 100), ['i' => $i]);
        }
        $logger->close();

        $base = $this->tmp . DIRECTORY_SEPARATOR . 'rot.log';
        $this->assertFileExists($base);
        $this->assertFileExists($base . '.1');
        $this->assertFileExists($base . '.2');
        $this->assertFileExists($base . '.3');
        $this->assertFileDoesNotExist($base . '.4');
        if (PHP_OS_FAMILY !== 'Windows') {
            clearstatcache(true);
            foreach ([$base, $base . '.1', $base . '.2', $base . '.3'] as $path) {
                $this->assertSame('0640', substr(sprintf('%o', fileperms($path)), -4), 'rotated files keep the configured private mode');
            }
        }

        $seen = [];
        foreach ([$base . '.3', $base . '.2', $base . '.1', $base] as $file) {
            foreach ($this->lines($file) as $line) {
                $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $seen[] = $this->atInt($decoded, 'context', 'i');
                $this->assertLessThanOrEqual(2048 + 400, strlen((string) file_get_contents($file)));
            }
        }
        $this->assertSame(range($seen[0], 40), $seen, 'retained generations are contiguous and in order, ending with the newest line');
        $this->assertGreaterThan(1, $seen[0], 'the oldest lines were dropped by retention');
    }

    public function testRotationByAgeDropsOldGenerations(): void
    {
        $directory = LogDirectory::at($this->tmp);
        $base = $directory->path . DIRECTORY_SEPARATOR . 'age.log';
        file_put_contents($base . '.2', "ancient\n");
        touch($base . '.2', time() - 100_000);
        $handler = new RotatingFileHandler($directory, 'age.log', maxBytes: 1024, maxFiles: 5, maxAgeSeconds: 3600);
        $logger = new Logger('app', [$handler], failurePolicy: FailurePolicy::Throw);

        for ($i = 0; $i < 20; ++$i) {
            $logger->info(str_repeat('a', 100));
        }
        $logger->close();

        $this->assertFileExists($base . '.1');
        foreach (glob($base . '*') ?: [] as $file) {
            $this->assertStringNotContainsString('ancient', (string) file_get_contents($file), 'the generation older than maxAgeSeconds is gone');
        }
    }

    public function testASingleOversizedRecordIsStillWritten(): void
    {
        $handler = new RotatingFileHandler(LogDirectory::at($this->tmp), 'big.log', maxBytes: 1024, maxFiles: 2);
        $logger = new Logger('app', [$handler], failurePolicy: FailurePolicy::Throw);
        $logger->info(str_repeat('b', 3000));
        $logger->info('after');
        $logger->close();

        $this->assertCount(1, $this->lines($this->tmp . DIRECTORY_SEPARATOR . 'big.log'));
        $this->assertCount(1, $this->lines($this->tmp . DIRECTORY_SEPARATOR . 'big.log.1'));
    }

    public function testRotationParametersAreValidated(): void
    {
        $directory = LogDirectory::at($this->tmp);
        foreach ([[10, 3], [2048, 0], [2048, 5000]] as [$bytes, $files]) {
            try {
                new RotatingFileHandler($directory, 'x.log', $bytes, $files);
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDailyFilesFollowTheRecordDateAndRetentionIsEnforced(): void
    {
        $clock = new FixedClock('2026-12-01T23:59:00+00:00');
        $directory = LogDirectory::at($this->tmp);
        file_put_contents($this->tmp . DIRECTORY_SEPARATOR . 'app-2026-11-01.log', "very old\n");
        file_put_contents($this->tmp . DIRECTORY_SEPARATOR . 'app-2026-11-28.log', "inside window\n");
        file_put_contents($this->tmp . DIRECTORY_SEPARATOR . 'other-2026-11-01.log', "someone else's\n");
        file_put_contents($this->tmp . DIRECTORY_SEPARATOR . 'app-notes.txt', "unrelated\n");

        $handler = new DailyFileHandler($directory, 'app', retentionDays: 7);
        $logger = new Logger('app', [$handler], clock: $clock, failurePolicy: FailurePolicy::Throw);
        $logger->info('before midnight');
        $clock->advance(120);
        $logger->info('after midnight');
        $logger->close();

        $this->assertCount(1, $this->lines($this->tmp . '/app-2026-12-01.log'));
        $this->assertCount(1, $this->lines($this->tmp . '/app-2026-12-02.log'));
        $this->assertFileDoesNotExist($this->tmp . '/app-2026-11-01.log');
        $this->assertFileExists($this->tmp . '/app-2026-11-28.log');
        $this->assertFileExists($this->tmp . '/other-2026-11-01.log');
        $this->assertFileExists($this->tmp . '/app-notes.txt');
    }

    public function testDailyMaxFilesKeepsTheNewest(): void
    {
        $directory = LogDirectory::at($this->tmp);
        foreach (['2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13'] as $day) {
            file_put_contents($this->tmp . DIRECTORY_SEPARATOR . "d-$day.log", "x\n");
        }
        $handler = new DailyFileHandler($directory, 'd', retentionDays: 30, maxFiles: 2);
        $logger = new Logger('app', [$handler], clock: new FixedClock('2026-12-14T00:00:00+00:00'), failurePolicy: FailurePolicy::Throw);
        $logger->info('today');
        $logger->close();

        $this->assertSame(['d-2026-12-13.log', 'd-2026-12-14.log'], array_values(array_filter(scandir($this->tmp) ?: [], static fn (string $f): bool => str_starts_with($f, 'd-'))));
    }

    public function testDailyDatesAreUtcWhateverTheRecordZone(): void
    {
        $handler = new DailyFileHandler(LogDirectory::at($this->tmp), 'z');

        $path = $handler->pathFor(new DateTimeImmutable('2026-12-19T23:30:00-03:00'));

        $this->assertStringEndsWith('z-2026-12-20.log', $path);
    }

    public function testDailyPrefixIsValidated(): void
    {
        $this->expectException(InvalidLogPathException::class);
        new DailyFileHandler(LogDirectory::at($this->tmp), '../evil');
    }

    public function testStreamHandlerWritesToAnExistingStreamAndNeverClosesIt(): void
    {
        $stream = fopen('php://memory', 'r+b');
        $this->assertIsResource($stream);
        $handler = new StreamHandler($stream, Level::Warning);
        $record = new LogRecord(new DateTimeImmutable('2026-01-01T00:00:00+00:00'), 'a', Level::Error, 'to memory');

        $handler->handle($record);
        $handler->handle($record->withMessage('second'));
        $handler->close();
        rewind($stream);

        $this->assertCount(2, explode("\n", trim((string) stream_get_contents($stream))));
        $this->assertTrue(is_resource($stream));
        fclose($stream);
    }

    public function testStreamHandlerReportsAStreamThatRefusesData(): void
    {
        $stream = fopen('php://memory', 'rb');
        $this->assertIsResource($stream);
        $reporter = new CollectingFailureReporter();
        $logger = new Logger('a', [new StreamHandler($stream)], reporter: $reporter);

        $logger->error('x');

        $this->assertCount(1, $reporter->failures());
        fclose($stream);
    }

    public function testStreamHandlerRejectsClosedStreams(): void
    {
        $closed = fopen('php://memory', 'r+b');
        $this->assertIsResource($closed);
        fclose($closed);

        $this->expectException(InvalidArgumentException::class);
        new StreamHandler($closed);
    }

    public function testStderrHandlerWritesLinesToTheErrorStream(): void
    {
        $script = $this->tmp . DIRECTORY_SEPARATOR . 'stderr.php';
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '$l = new GouveaTech\Logging\Logger("cli", [new GouveaTech\Logging\Handler\StderrHandler()]);'
            . '$l->error("to stderr password=hunter2");');
        $process = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        proc_close($process);

        $this->assertSame('', $stdout);
        $this->assertStringContainsString('cli.ERROR: to stderr password=[REDACTED]', (string) $stderr);
        $this->assertStringNotContainsString('hunter2', (string) $stderr);
    }

    public function testStderrHandlerReopensAfterClose(): void
    {
        $handler = new StderrHandler(Level::Emergency);
        $handler->close();
        $this->assertFalse($handler->isHandling(Level::Error));
        $this->assertTrue($handler->isHandling(Level::Emergency));
    }

    /**
     * Several real processes append and rotate concurrently: no line may be torn, interleaved or lost.
     */
    public function testConcurrentProcessesNeverTearOrLoseLines(): void
    {
        $processes = 4;
        $each = 150;
        $this->runWriters($processes, $each, 'plain');

        $lines = $this->lines($this->tmp . DIRECTORY_SEPARATOR . 'shared.log');
        $this->assertCount($processes * $each, $lines);
        $perWorker = [];
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            $this->assertIsArray($decoded, 'every line is a complete JSON object: ' . substr($line, 0, 80));
            $perWorker[$this->atString($decoded, 'context', 'worker')][] = $this->atInt($decoded, 'context', 'i');
        }
        $this->assertCount($processes, $perWorker);
        foreach ($perWorker as $sequence) {
            $this->assertSame(range(0, $each - 1), $sequence, 'each worker keeps its own order');
        }
    }

    public function testConcurrentRotationLosesNothingWhileRetentionIsLargeEnough(): void
    {
        $processes = 4;
        $each = 120;
        $this->runWriters($processes, $each, 'rotating', 20_000, 50);

        $total = 0;
        $seen = [];
        foreach (scandir($this->tmp) ?: [] as $entry) {
            if (!str_starts_with($entry, 'shared.log')) {
                continue;
            }
            foreach ($this->lines($this->tmp . DIRECTORY_SEPARATOR . $entry) as $line) {
                $decoded = json_decode($line, true);
                $this->assertIsArray($decoded, 'no torn line in ' . $entry);
                $seen[$this->atString($decoded, 'context', 'worker') . ':' . $this->atInt($decoded, 'context', 'i')] = true;
                ++$total;
            }
        }
        $this->assertSame($processes * $each, $total);
        $this->assertCount($processes * $each, $seen, 'no duplicates and no losses');
        $this->assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'shared.log.1', 'rotation really happened');
    }

    private function runWriters(int $processes, int $lines, string $mode, int $maxBytes = 0, int $maxFiles = 0): void
    {
        $running = [];
        for ($worker = 0; $worker < $processes; ++$worker) {
            $command = [PHP_BINARY, __DIR__ . '/../Support/writer.php', $this->tmp, 'shared.log', (string) $worker, (string) $lines, $mode, (string) $maxBytes, (string) $maxFiles];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);
            $running[] = [$process, $pipes];
        }
        foreach ($running as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($process), 'writer exited cleanly: ' . $output);
        }
    }
}
