# Integration guide

## Standalone

Build the loggers once at bootstrap, derive per request, close at shutdown.

```php
$redactor = Redactor::default()->withSensitiveKeys('customer_ref')->withAllowedKeys('token_count');
$directory = LogDirectory::at('/var/log/myapp');

$app = new Logger('app', [
    new RotatingFileHandler($directory, 'app.log', formatter: new JsonFormatter()),
    new StderrHandler(Level::Error),
], [new StaticFieldsProcessor(['service' => 'billing', 'release' => '1.4.2'])], $redactor);
$audit = new Logger('audit', [new DailyFileHandler($directory, 'audit', retentionDays: 90, formatter: new JsonFormatter())], redactor: $redactor);
$logs = new LogManager(['app' => $app, 'audit' => $audit], 'app');
register_shutdown_function(static fn () => $logs->close());
```

Use one `Redactor` for all channels so the same key rules apply everywhere.

## Core

```php
$application->registerProvider(new LoggingServiceProvider($logs));
$logger = $application->container()->get(LoggerInterface::class);   // the default channel (immutable)
$manager = $application->container()->get(LogManager::class);
```

The provider registers prebuilt immutable instances and closes the handlers on `shutdown()`. Resolve per-request scope with `$logger->withTenant(...)`, never by mutating the registered instance. The Core package is optional; the provider is only loaded if you use it.

## Multitenant

```php
$requestLogger = TenantLogger::forContext($logger, $tenantContext);   // tenant_id = "text:acme" / "integer:42"
```

The canonical value keeps text tenant `"42"` and integer tenant `42` apart. Resolve the tenant from trusted state (the Multitenant resolver), not from a raw header. Without Multitenant call `->withTenant($id)` with an identifier you obtained yourself; the format is validated.

## HTTP correlation

```php
$middleware = new CorrelationMiddleware('X-Request-Id');   // register early in the PSR-15 pipeline
// in a handler:
$id = $request->getAttribute(CorrelationMiddleware::ATTRIBUTE);
$requestLogger = $logger->withCorrelationId($id instanceof CorrelationId ? $id : CorrelationId::generate());
```

Inbound ids that are not 8-64 characters of `[A-Za-z0-9._:-]` are replaced, so a client can neither inject control characters nor choose an arbitrary-length value.

## Workers, queues and Fibers

- One base logger per process; one derived copy per job: `$jobLogger = $base->with(['job' => $id])->withTenant($tenant)`.
- Never store the derived logger in a static property or a long-lived service; pass it down.
- Fibers sharing a base logger are isolated because scope lives in the copy each Fiber holds. A handler call never suspends a Fiber.
- Several processes may write the same file or rotate it; `flock` serialises them. Prefer one file per process if you cannot tolerate lock waits.
- Call `$logger->close()` on shutdown; a long-running worker that forks must reopen handles in the child (a closed handler reopens lazily).

## Operating files

- The directory must be owned by the application user and not writable by others. `LogDirectory::at($path, create: true, mode: 0750)` creates it that way.
- Logrotate users: use `copytruncate` (or keep this package's rotation). A plain rename rotation leaves the process writing to the renamed file until it reopens (a handler is reopened only after `close()` or when the file's link count reaches zero).
- Monitor stderr (or replace the failure reporter) so a full disk is noticed.

## Testing your application

```php
$memory = new InMemoryHandler();
$logger = new Logger('test', [$memory], clock: new FixedClock('2026-01-01T00:00:00+00:00'), failurePolicy: FailurePolicy::Throw);
// ... exercise code ...
self::assertTrue($memory->hasRecord(Level::Warning, 'Payment retry'));
```

`FailurePolicy::Throw` makes logging faults fail your tests. Assert redaction on `$memory->records()[0]->context`.
