# API reference

All classes are in `GouveaTech\Logging`. Anything marked `@internal` is not part of the public API.

## Logger

```php
new Logger(
    string $channel,                       // 1-64 of [A-Za-z0-9_.-]
    array $handlers = [],                  // HandlerInterface[]
    array $processors = [],                // ProcessorInterface[]
    ?Redactor $redactor = null,            // Redactor::default()
    ?ClockInterface $clock = null,         // SystemClock (UTC)
    FailurePolicy $failurePolicy = FailurePolicy::Report,
    ?FailureReporterInterface $reporter = null,   // StderrFailureReporter
    array $context = [],                   // default context
    array $scope = [],                     // forced "extra" fields
);
```

`Logger` implements `Psr\Log\LoggerInterface` (via `AbstractLogger`). Derivation methods return **new** loggers sharing the same handlers:

| Method | Effect |
|---|---|
| `with(array $context)` | Default context merged under each call's own context. |
| `withChannel(string)` | Same handlers, other channel name. |
| `withTenant(string $id)` | Stamps `extra.tenant_id`. 1-128 of `[A-Za-z0-9._:-]`, else `InvalidArgumentException`. |
| `withCorrelationId(CorrelationId\|string)` | Stamps `extra.correlation_id` (8-64 of `[A-Za-z0-9._:-]`). |
| `withScope(array $fields)` | Stamps named scalar fields. Names `[A-Za-z0-9_.-]{1,64}`. Scope wins over processors and call context. |
| `withHandler()`, `withProcessor()` | Append a component. |
| `close()` | Close all handlers (reported per failure policy). |

Semantics: an unknown level throws `Psr\Log\InvalidArgumentException` even when no handler would accept it. Only exact lower-case PSR-3 level strings are accepted. Placeholders are `{[A-Za-z0-9_.]+}`; values of sensitive keys are never expanded.

## LogManager

`new LogManager(array $channels, string $defaultChannel)`: immutable map of name to `Logger`. `channel(?string)`, `has()`, `channelNames()`, `withChannel(name, logger)`, `close()`. Itself a PSR-3 logger over the default channel. Unknown channel: `UnknownChannelException`.

## Level and LogRecord

`Level` is an int-backed enum: Debug 100, Info 200, Notice 250, Warning 300, Error 400, Critical 500, Alert 550, Emergency 600. `Level::fromPsr(mixed)`, `->psr()`, `->isAtLeast()`.

`LogRecord` (immutable): `datetime`, `channel`, `level`, `message`, `context`, `extra`, plus `withExtra()`, `withContext()`, `withMessage()`. Records reaching handlers are redacted, bounded and JSON-safe.

## Redactor

`Redactor::default()` then immutable `with*` calls:

| Method | Purpose |
|---|---|
| `withSensitiveKeys(string ...$keys)` | Extra keys. Matching is on the normalised name (lower case, ASCII letters and digits only) by containment. |
| `withAllowedKeys(string ...$keys)` | Exact normalised names never treated as sensitive by key. |
| `withPattern($name, $regex, $replacement, $hints)` | Extra value pattern; `$hints` are optional case-insensitive substrings that gate it. Invalid regex: `InvalidArgumentException`. |
| `withPersonalData()` | Personal-data keys plus e-mail, CPF, CNPJ and Luhn-checked card patterns. Off by default. |
| `withLimits(maxDepth=6, maxItems=100, maxStringBytes=8192, maxNodes=2000, maxMessageBytes=16384)` | Processing bounds. |
| `withExceptionTraces(bool)` | Up to 20 frames (file, line, class, function; never arguments). |

Direct use: `redactArray()`, `redactValue()`, `redactMessage()`, `redactText()`, `interpolate()`, `isSensitiveKey()`.

Default sensitive fragments: password, passwd, passphrase, pwd, secret, token, apikey, accesskey, privatekey, secretkey, signingkey, encryptionkey, authorization, cookie, credential, sessionid, phpsessid, csrf, xsrf, bearer, connectionstring, clientassertion. Exact: auth, pass, pin, otp, sid, jwt, dsn, cvv, cvc.

At logger dispatch, an entry matched by a sensitive key is emitted under the generic `[REDACTED]` key with a `[REDACTED]` value. This also removes untrusted secret text embedded in the original key name. Non-empty strings and finite numeric values found under sensitive keys are scrubbed from message, context, extra and rendered exception fields in that same record. If the bounded scan cannot inspect all relevant values, including an opaque object or resource under a sensitive key, textual fields fail closed to `[REDACTED]`. Free-text pattern matching remains best effort for secrets without a keyed copy.

Rendering rules: `null`/bool/int unchanged; float `NAN`/`INF` become strings; strings are UTF-8 repaired, truncated (`...[truncated N bytes]`) and pattern-redacted; arrays are bounded (`[truncated: depth limit]`, `[N more items truncated]`, `[truncated: node limit]`); `Throwable` becomes `{class, message, code, file, line, previous, trace?}`; `DateTimeInterface` ISO-8601 with microseconds; enums by value or name; `Stringable` via guarded `__toString()`; any other object `[object ClassName]`; resources `[resource type]`.

## Formatters

- `TextFormatter`: `[timestamp] channel.LEVEL: message {context} {extra}`; `TextFormatter::escape()` is public.
- `JsonFormatter`: `{"timestamp","channel","level","level_value","message","context","extra"}` per line; on an unencodable structure keeps the message and sets `log_error`.
- Custom: implement `FormatterInterface::format(LogRecord): string` returning one `\n`-terminated line. Built-in handlers refuse anything else.

## Handlers

All built-in handlers accept `Level $level` (minimum) and `?FormatterInterface $formatter` (default text).

| Class | Notes |
|---|---|
| `LogDirectory::at(string $path, bool $create = false, int $mode = 0750)` | Absolute path, no `..`, writable; canonicalised. `->file($name)` validates a name. |
| `FileHandler(LogDirectory, string $fileName, ..., int $fileMode = 0640)` | Locked append. On POSIX, mode must be `0600`–`0666` without execute bits; new and rotated files are created at that mode. Windows ignores mode bits. |
| `RotatingFileHandler(LogDirectory, $fileName, int $maxBytes = 10485760, int $maxFiles = 5, ?int $maxAgeSeconds = null, ...)` | `maxBytes >= 1024`, `1 <= maxFiles <= 1000`. Generations `name.1`..`name.N`. |
| `DailyFileHandler(LogDirectory, string $prefix, int $retentionDays = 14, ?int $maxFiles = null, ...)` | `prefix-YYYY-MM-DD.log` by the record's UTC date; pruning only touches this prefix's exact names, when a new day starts. |
| `StderrHandler` | Lazily opened `php://stderr`. |
| `StreamHandler($stream)` | A stream you opened; never closed by the handler. |
| `InMemoryHandler(Level, int $maxRecords = 1000)` | `records()`, `hasRecord()`, `dropped()`, `clear()`. |
| `FilterHandler(HandlerInterface, Level $min, ?Level $max, ?Closure $predicate)` | Level band and predicate. |

Custom handler: implement `HandlerInterface` (`isHandling`, `handle`, `close`) or extend `AbstractHandler` and implement `write(string $line, LogRecord $record)`.

## Failures

`FailurePolicy::Report` (default) sends `HandlerFailure[]` to a `FailureReporterInterface` (`StderrFailureReporter`, `CollectingFailureReporter`); `FailurePolicy::Throw` throws `LoggingException` (with `->failures`) after all handlers ran. A failure contains the component class, exception class and a fixed generic reason. The original exception message is omitted because arbitrary processor, formatter and handler errors can contain unredacted record data.

## Correlation, processors, clocks

- `CorrelationId::generate()`, `fromString()` (throws on bad shape), `fromUntrusted(?string)` (replaces bad input).
- `Http\CorrelationMiddleware(string $header = 'X-Request-Id')` sets request attribute `gouveatech.correlation_id` (a `CorrelationId`) and echoes the header. Needs `psr/http-server-middleware`.
- `StaticFieldsProcessor(array)`, `CallbackProcessor(Closure)`; implement `ProcessorInterface` for others.
- `SystemClock`, `FixedClock(set(), advance())`; implement `ClockInterface`.

## Benchmarks

`composer benchmark`. Each scenario runs in a fresh PHP process: 500 warm-ups, 5,000 timed calls (volume: 20,000). Representative run, PHP 8.5.13, Windows 11, no opcache, two consecutive runs:

| Scenario | median us | p95 us | records/s | peak KiB |
|---|---|---|---|---|
| discarded (below all handler levels) | 0.9 | 1.0 | ~910,000-980,000 | 1,907 |
| simple message, counting sink | 5.4-5.5 | 5.9-6.5 | ~165,000-168,000 | 1,913 |
| 12-key context + nested array | 35.3-35.5 | 45-47 | ~26,000-27,000 | 1,914 |
| 3 secrets in message + 4 sensitive keys | 46.4-47.9 | 59-98 | ~18,700-20,100 | 1,914 |
| 3 handlers | 33.3-34.2 | 44 | ~27,300-27,900 | 1,914 |
| JSON formatter, memory stream | 43.1-43.2 | 57-62 | ~21,300-21,500 | 1,936 |
| text formatter, memory stream | 42.6-42.8 | 54-55 | ~21,800-22,200 | 1,944 |
| text, real file (flock + append) | 86-88 | 156-185 | ~9,300-10,700 | 1,987 |
| 20,000 JSON records, real file | 85-86 | 109-159 | ~10,200-11,200 | 3,323 |

Memory is flat across 20,000 records. These figures are for this machine only. No other logging library was measured, so nothing here is a comparison with Monolog, Laravel or Symfony.
