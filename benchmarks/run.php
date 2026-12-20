<?php

declare(strict_types=1);

use GouveaTech\Logging\Clock\FixedClock;
use GouveaTech\Logging\Contract\HandlerInterface;
use GouveaTech\Logging\Formatter\JsonFormatter;
use GouveaTech\Logging\Formatter\TextFormatter;
use GouveaTech\Logging\Handler\FileHandler;
use GouveaTech\Logging\Handler\LogDirectory;
use GouveaTech\Logging\Handler\StreamHandler;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\Logger;
use GouveaTech\Logging\LogRecord;
use GouveaTech\Logging\Redaction\Redactor;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Reproducible micro-benchmarks. Every scenario runs in its own PHP process (fresh memory, no shared opcache
 * warm state between scenarios): 500 warm-up calls, then 5,000 individually timed calls (20,000 in the
 * "volume" scenario). Results are for this machine and this PHP build only; no other library is measured, so
 * nothing here supports a claim about Monolog, Laravel or Symfony.
 *
 * Usage: php benchmarks/run.php            (all scenarios)
 *        php benchmarks/run.php <scenario> (one scenario, used internally)
 */
final class CountingSink implements HandlerInterface
{
    public int $count = 0;

    public function __construct(private readonly Level $level = Level::Debug)
    {
    }

    public function isHandling(Level $level): bool
    {
        return $level->value >= $this->level->value;
    }

    public function handle(LogRecord $record): void
    {
        ++$this->count;
    }

    public function close(): void
    {
    }
}

$scenarios = [
    'discarded' => 'Record below every handler level (debug vs error threshold)',
    'simple' => 'Message only, counting sink',
    'context' => 'Message + 12-key structured context with a nested array, counting sink',
    'redaction' => 'Message with 3 secrets + context with 4 sensitive keys, counting sink',
    'handlers' => 'Same record to 3 handlers (counting sinks)',
    'json' => 'JSON formatter to an in-memory stream',
    'text' => 'Text formatter to an in-memory stream',
    'file' => 'Text formatter to a real file (flock + append per record)',
    'volume' => '20,000 context records to a real file (throughput and peak memory)',
];

$only = $argv[1] ?? null;
if ($only === null) {
    printf("PHP %s on %s; per scenario: 500 warm-ups, then 5,000 timed calls (volume: 20,000).\n", PHP_VERSION, PHP_OS_FAMILY);
    printf("%-10s | %-9s | %-6s | %-9s | %-9s | %s\n", 'Scenario', 'median us', 'p95 us', 'rec/s', 'peak KiB', 'What it measures');
    foreach ($scenarios as $name => $description) {
        $process = proc_open([PHP_BINARY, __FILE__, $name], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start a benchmark scenario.');
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('Benchmark scenario failed: ' . $name . ' ' . $stderr);
        }
        [$median, $p95, $rate, $peak] = array_map('floatval', explode(' ', trim((string) $stdout)));
        printf("%-10s | %9.2f | %6.2f | %9.0f | %9.0f | %s\n", $name, $median, $p95, $rate, $peak, $description);
    }
    exit(0);
}

$context = [
    'user_id' => 1042, 'request_id' => 'req-7f3a9c', 'method' => 'POST', 'path' => '/api/orders', 'status' => 201,
    'duration_ms' => 12.7, 'ip' => '203.0.113.9', 'agent' => 'bench/1.0', 'ok' => true, 'tags' => ['a', 'b', 'c'],
    'order' => ['id' => 99, 'total' => 123.45, 'items' => 3], 'region' => 'br-sp',
];
$secretContext = ['password' => 'hunter2', 'api_key' => 'abcd1234', 'token' => 'zzz', 'user' => 'bob'];
$secretMessage = 'login failed password=hunter2 Authorization: Bearer abcdefghijklmnop url=mysql://u:pw123456@db/x';

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-logging-bench-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
$memory = fopen('php://memory', 'r+b') ?: throw new RuntimeException('Unable to open a memory stream.');
$clock = new FixedClock('2026-12-19T10:00:00+00:00');
$sink = new CountingSink();
$timed = 5000;
$message = 'order created';
$level = 'info';

switch ($only) {
    case 'discarded':
        $logger = new Logger('bench', [new CountingSink(Level::Error)], clock: $clock);
        $level = 'debug';
        $call = static fn () => $logger->log('debug', 'ignored {x}', ['x' => 1] + $context);
        break;
    case 'simple':
        $logger = new Logger('bench', [$sink], clock: $clock);
        $call = static fn () => $logger->info($message);
        break;
    case 'context':
        $logger = new Logger('bench', [$sink], clock: $clock);
        $call = static fn () => $logger->info('order {order.id} created', $context);
        break;
    case 'redaction':
        $logger = new Logger('bench', [$sink], clock: $clock);
        $call = static fn () => $logger->error($secretMessage, $secretContext + $context);
        break;
    case 'handlers':
        $logger = new Logger('bench', [new CountingSink(), new CountingSink(Level::Info), new CountingSink(Level::Error)], clock: $clock);
        $call = static fn () => $logger->error($message, $context);
        break;
    case 'json':
        $logger = new Logger('bench', [new StreamHandler($memory, formatter: new JsonFormatter())], clock: $clock);
        $call = static function () use ($logger, $context, $memory, $message): void {
            $logger->info($message, $context);
            ftruncate($memory, 0);
            rewind($memory);
        };
        break;
    case 'text':
        $logger = new Logger('bench', [new StreamHandler($memory, formatter: new TextFormatter())], clock: $clock);
        $call = static function () use ($logger, $context, $memory, $message): void {
            $logger->info($message, $context);
            ftruncate($memory, 0);
            rewind($memory);
        };
        break;
    case 'file':
        $logger = new Logger('bench', [new FileHandler(LogDirectory::at($tmp), 'bench.log')], clock: $clock);
        $call = static fn () => $logger->info($message, $context);
        break;
    case 'volume':
        $timed = 20000;
        $logger = new Logger('bench', [new FileHandler(LogDirectory::at($tmp), 'bench.log', formatter: new JsonFormatter())], clock: $clock);
        $call = static fn () => $logger->info($message, $context);
        break;
    default:
        fwrite(STDERR, "Unknown scenario\n");
        exit(2);
}

for ($i = 0; $i < 500; ++$i) {
    $call();
}
$times = [];
$start = hrtime(true);
for ($i = 0; $i < $timed; ++$i) {
    $t = hrtime(true);
    $call();
    $times[] = (hrtime(true) - $t) / 1000;
}
$total = (hrtime(true) - $start) / 1e9;
sort($times);
$logger->close();

foreach (glob($tmp . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    unlink($file);
}
rmdir($tmp);

printf("%.4f %.4f %.0f %.0f\n", $times[intdiv($timed, 2)], $times[(int) floor($timed * 0.95)], $timed / $total, memory_get_peak_usage(false) / 1024);
