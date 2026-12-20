<?php

declare(strict_types=1);

// Child process used by the concurrency tests: php writer.php <dir> <file> <worker-id> <lines> <mode> [maxBytes] [maxFiles]
use GouveaTech\Logging\Formatter\JsonFormatter;
use GouveaTech\Logging\Handler\FileHandler;
use GouveaTech\Logging\Handler\LogDirectory;
use GouveaTech\Logging\Handler\RotatingFileHandler;
use GouveaTech\Logging\Logger;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$arguments = [];
foreach ((array) ($_SERVER['argv'] ?? []) as $argument) {
    $arguments[] = is_string($argument) ? $argument : '';
}
$arg = static fn (int $index): string => $arguments[$index] ?? '';
$dir = $arg(1);
$file = $arg(2);
$worker = $arg(3);
$lines = (int) $arg(4);
$mode = $arg(5);
$directory = LogDirectory::at($dir);
$handler = $mode === 'rotating'
    ? new RotatingFileHandler($directory, $file, (int) $arg(6), (int) $arg(7), formatter: new JsonFormatter())
    : new FileHandler($directory, $file, formatter: new JsonFormatter());
$logger = new Logger('worker', [$handler], failurePolicy: GouveaTech\Logging\Failure\FailurePolicy::Throw);

for ($i = 0; $i < $lines; ++$i) {
    $logger->info('w{worker} line {i} {pad}', ['worker' => $worker, 'i' => $i, 'pad' => str_repeat('x', 200)]);
}
$logger->close();
