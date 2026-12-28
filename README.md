# gouveatech/logging

PSR-3 structured logging for PHP 8.1 to 8.5, built for multi-tenant applications: automatic **secret redaction before any output**, injection-safe formatters, locked and rotating file handlers, immutable per-request scope (correlation id, tenant) and an injectable clock. It has one runtime dependency, `psr/log`, and works without any other GouveaTech package.

## Install

```bash
composer require gouveatech/logging:^0.2
```

Version `0.2.1` is the current source-available release. The published `0.1.0` release remains under its original MIT terms.

## Quick start

```php
use GouveaTech\Logging\Formatter\JsonFormatter;
use GouveaTech\Logging\Handler\{LogDirectory, RotatingFileHandler, StderrHandler};
use GouveaTech\Logging\{Level, Logger};

$directory = LogDirectory::at('/var/log/myapp', create: true);   // absolute, validated, canonical

$logger = new Logger('app', [
    new RotatingFileHandler($directory, 'app.log', maxBytes: 10_485_760, maxFiles: 5, formatter: new JsonFormatter()),
    new StderrHandler(Level::Error),
]);

$logger->info('Order {order} paid by {user}', ['order' => 1001, 'user' => 'ana']);
$logger->error('Gateway failed', ['exception' => $e, 'password' => $secret]);   // password => [REDACTED]
```

Per request, derive an immutable copy; never mutate a shared logger:

```php
$requestLogger = $logger->withTenant('acme')->withCorrelationId($correlationId)->with(['route' => 'orders.show']);
```

## What it does

| Area | Behavior |
|---|---|
| PSR-3 | `Logger` implements `Psr\Log\LoggerInterface`; all eight levels; `{placeholder}` interpolation; `exception` context key; unknown level throws `Psr\Log\InvalidArgumentException`. |
| Redaction | Entries under keys such as `password`, `token`, `api_key`, `authorization`, `cookie`, `secret`, `credentials` are collapsed to a generic redacted key at any depth, so untrusted key names cannot carry secrets to a handler. Non-empty string and finite numeric values from sensitive entries are scrubbed from message, context, extra and exception text. Free text is also scanned for bearer tokens, JWTs, URL credentials, `key=value` pairs, header lines, private-key blocks and well-known token formats. Add keys, patterns and an opt-in personal-data preset (e-mail, CPF, CNPJ, Luhn-checked cards). |
| Injection safety | Text output escapes CR, LF, control characters, line separators and bidi overrides; JSON output is one object per line; a formatter producing more than one line is refused. |
| Bounded work | Depth, items per array, total nodes, string length and message length are capped; invalid UTF-8 is repaired; recursion terminates. |
| Handlers | `FileHandler`, `RotatingFileHandler` (size, count, age), `DailyFileHandler` (UTC day, retention days/count), `StderrHandler`, `StreamHandler`, `InMemoryHandler` (tests), `FilterHandler` (level band, predicate). |
| Files | Only validated file names inside a canonical `LogDirectory`; symlinks refused; `flock` around every write and rotation; new files are created directly with their configured POSIX read/write mode (`0640` by default), without a broader permission window. |
| Channels | `LogManager` is an immutable map of independent loggers (`app`, `audit`, `security`...) with their own handlers and levels. |
| Scope | `withTenant()`, `withCorrelationId()`, `withScope()` stamp fields into `extra` that call context and processors cannot override. `CorrelationMiddleware` (PSR-15, optional) validates inbound `X-Request-Id`. |
| Failures | A failing handler never stops the others and is never silent: `FailurePolicy::Report` (default, to stderr) or `FailurePolicy::Throw` after all handlers ran. Reports contain the component and exception classes, with exception text omitted because it can contain record data. Records that cannot be redacted are not delivered. |
| Testing | `FixedClock`, `InMemoryHandler`, `CollectingFailureReporter`. |
| Core | `LoggingServiceProvider` (optional) registers `LogManager` and `Psr\Log\LoggerInterface`. |

## What it does not do

- It does not find every secret or personal datum in arbitrary text. Reliable redaction is by **key**; free-text scanning is best-effort. Keep secrets out of messages and put them in context under a sensitive key.
- It does not impose a database schema, ship remote or queue handlers, or promise performance relative to other libraries. See [ARCHITECTURE.md](ARCHITECTURE.md) and [THREAT-MODEL.md](THREAT-MODEL.md).

## Documentation

- [docs/API.md](docs/API.md): contracts and configuration reference
- [docs/INTEGRATION.md](docs/INTEGRATION.md): Core, multitenant, HTTP, workers, Fibers
- [docs/AI.md](docs/AI.md) and [docs/ai/](docs/ai/): guidance for coding agents
- [ARCHITECTURE.md](ARCHITECTURE.md), [THREAT-MODEL.md](THREAT-MODEL.md), [SECURITY.md](SECURITY.md), [CHANGELOG.md](CHANGELOG.md)
- `examples/demo.php` (run `composer demo`) and `benchmarks/run.php` (run `composer benchmark`)

## Quality gate

`composer check` runs `composer validate --strict`, PHP lint, PHPUnit, PHPStan at the maximum level without baseline or ignores, `composer audit` and the demo. CI covers PHP 8.1 to 8.5 on Ubuntu and Windows.

## License

Versions 0.2.0 and 0.2.1 are source-available under the MIT License, Commons Clause 1.0 and GouveaTech Commercial Integration and Attribution Addendum 1.0. They permit free use, study, modification, redistribution and integration into commercial software and paid SaaS products with substantial independent functionality, including where the package contributes substantially to product value. Selling or hosting the Software itself, or a substantially equivalent renamed or mechanically modified package, remains restricted. Preserve original notices and identify authorship accurately. The published 0.1.0 release remains under its original terms. This is not an OSI-approved Open Source license. See [LICENSE](LICENSE).
