<?php

declare(strict_types=1);

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Logging\Clock\FixedClock;
use GouveaTech\Logging\Core\LoggingServiceProvider;
use GouveaTech\Logging\Formatter\JsonFormatter;
use GouveaTech\Logging\Handler\DailyFileHandler;
use GouveaTech\Logging\Handler\FilterHandler;
use GouveaTech\Logging\Handler\InMemoryHandler;
use GouveaTech\Logging\Handler\LogDirectory;
use GouveaTech\Logging\Handler\RotatingFileHandler;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogManager;
use GouveaTech\Logging\Logger;
use GouveaTech\Logging\Processor\StaticFieldsProcessor;
use GouveaTech\Logging\Redaction\Redactor;
use Psr\Log\LoggerInterface;

$autoloadCandidates = [
    dirname(__DIR__) . '/vendor/autoload.php',
    dirname(__DIR__, 3) . '/autoload.php',
];
$autoload = null;
foreach ($autoloadCandidates as $candidate) {
    if (is_file($candidate)) {
        $autoload = $candidate;
        break;
    }
}
if ($autoload === null) {
    throw new RuntimeException('Composer autoloader not found.');
}
require $autoload;

// A throw-away directory: the demo writes real files, then removes them.
$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-logging-demo-' . bin2hex(random_bytes(4));
mkdir($directory, 0700);
$logDirectory = LogDirectory::at($directory);

$clock = new FixedClock('2026-12-19T10:00:00+00:00'); // deterministic timestamps
$memory = new InMemoryHandler();

// Channel "app": everything to a rotating text file, warnings and above also kept in memory.
// Channel "audit": JSON lines, one file per UTC day, 30 days retention.
$redactor = Redactor::default()->withSensitiveKeys('customer_ref');
$app = new Logger(
    'app',
    [
        new RotatingFileHandler($logDirectory, 'app.log', maxBytes: 1_048_576, maxFiles: 5),
        new FilterHandler($memory, Level::Warning),
    ],
    [new StaticFieldsProcessor(['service' => 'demo', 'env' => 'test'])],
    $redactor,
    $clock,
);
$audit = new Logger(
    'audit',
    [new DailyFileHandler($logDirectory, 'audit', retentionDays: 30, formatter: new JsonFormatter())],
    redactor: $redactor,
    clock: $clock,
);
$logs = new LogManager(['app' => $app, 'audit' => $audit], 'app');

// A request: the base loggers are shared, the request gets its own immutable copies.
$request = $logs->channel('app')->withTenant('acme')->withCorrelationId('req-demo-0001');
$request->info('Order {order} created for {user}', ['order' => 1001, 'user' => 'ana']);
$request->warning('Payment retry {attempt}', ['attempt' => 2, 'password' => 'hunter2', 'customer_ref' => 'C-77']);
$request->error('Gateway failed: Authorization: Bearer abcdefghijklmnop1234', [
    'exception' => new RuntimeException('connect to mysql://app:s3cr3tpass@db failed'),
]);
$logs->channel('audit')->withTenant('acme')->notice('Invoice {id} exported', ['id' => 'INV-9', 'token' => 'xyz']);

// Another tenant on the same shared loggers: no scope leaks between the two.
$logs->channel('app')->withTenant('globex')->info('Other tenant');

$logs->close();

echo "== app.log ==\n" . file_get_contents($directory . DIRECTORY_SEPARATOR . 'app.log');
echo "== audit-2026-12-19.log ==\n" . file_get_contents($directory . DIRECTORY_SEPARATOR . 'audit-2026-12-19.log');
printf("== in-memory warnings and above: %d ==\n", count($memory->records()));

$text = (string) file_get_contents($directory . DIRECTORY_SEPARATOR . 'app.log') . (string) file_get_contents($directory . DIRECTORY_SEPARATOR . 'audit-2026-12-19.log');
foreach (['hunter2', 's3cr3tpass', 'abcdefghijklmnop1234', 'xyz', 'C-77'] as $secret) {
    if (str_contains($text, $secret)) {
        fwrite(STDERR, "FAIL: secret leaked into the log files: $secret\n");
        exit(1);
    }
}
foreach (['"tenant_id":"acme"', 'tenant_id'] as $needle) {
    if (!str_contains($text, $needle)) {
        fwrite(STDERR, "FAIL: expected scope field missing: $needle\n");
        exit(1);
    }
}
if (substr_count($text, "\n") !== 5) {
    fwrite(STDERR, "FAIL: unexpected number of log lines\n");
    exit(1);
}

// Optional Core integration: the container hands out the same immutable logger.
$application = new Application(new ConfigRepository([]));
$application->registerProvider(new LoggingServiceProvider(new LogManager(['app' => new Logger('app', [$memory])], 'app')));
$application->boot();
$fromContainer = $application->container()->get(LoggerInterface::class);
if (!$fromContainer instanceof LoggerInterface) {
    fwrite(STDERR, "FAIL: the container did not provide a PSR-3 logger\n");
    exit(1);
}
$fromContainer->critical('Resolved from the Core container');
$application->shutdown();

foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    unlink($file);
}
rmdir($directory);

echo "Logging demo passed (redaction, scope isolation, rotation, daily files, JSON, channels, Core provider).\n";
