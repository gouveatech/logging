# Architecture

## Goals and non-goals

Goals: a PSR-3 logger that is safe by default (no secret leaves the process in clear, no input can forge a log line), cheap when a record is discarded, and free of shared mutable state so requests, Fibers, workers and tenants cannot influence each other.

Non-goals: remote shipping, queues, database schemas, log search, sampling, or detecting every personal datum in free text. Adapters for those can implement `HandlerInterface`.

## Record pipeline

```
Logger::log($level, $message, $context)
  1. Level::fromPsr($level)                 unknown level -> Psr\Log\InvalidArgumentException (always)
  2. handlers->isHandling($level)           none interested -> return (no clock, no interpolation, no processors)
  3. merge bound context, interpolate       Redactor::interpolate(): sensitive placeholders never expand
  4. clock->now(), new LogRecord
  5. processors (in order)                  a failing processor is reported; the record continues without it
  6. logger identity and scope              channel / level / timestamp stay logger-owned; tenant and correlation replace processor values
  7. redact message, context, extra         sensitive literal values are scrubbed across the whole record
                                            an incomplete or opaque sensitive-value scan hides text fields
                                            failure here = record is NOT delivered (fail closed)
  8. each interested handler->handle()      independent: one failure never blocks the others
  9. failures -> FailurePolicy              Report (reporter) or Throw (LoggingException) after step 8
```

Redaction is step 7, after every component that can add data and before any destination, so every handler (including custom ones) only ever receives redacted records. Sensitive field names and values are both replaced; non-empty string and finite numeric values under sensitive keys are also scrubbed if copied into another field of the same record.

## Components

| Namespace | Responsibility |
|---|---|
| `Logger`, `LogManager`, `LogRecord`, `Level` | Pipeline, channels, immutable record, level enum. |
| `Redaction\Redactor` | Normalises any PHP value to bounded JSON-safe data and removes secrets. Immutable; `with*()` returns copies. |
| `Formatter\*` | Turn a record into exactly one line. |
| `Handler\*` | Destinations. `AbstractHandler` enforces the one-line rule. |
| `Internal\LogFile` | Locked append, link refusal, rotation. `@internal`. |
| `Processor\*` | Add fields to `extra` before redaction. |
| `Correlation\CorrelationId`, `Http\CorrelationMiddleware` | Validated request identifiers. |
| `Failure\*` | Failure policy, reporters, sanitised failure descriptions. |
| `Clock\*` | `SystemClock` (UTC) and `FixedClock`. |
| `Core\LoggingServiceProvider`, `Multitenant\TenantLogger` | Optional bridges; nothing else imports Core or Multitenant. |

## State and isolation

- `Logger`, `LogManager`, `Redactor`, formatters and `LogRecord` are immutable. There are no static properties and no globals.
- Derived loggers (`with*`) share handler instances, so file handles are shared while scope fields are not. The scope of one request lives only in the copy that request created.
- A `Redactor` keeps one internal memo (key classification by SHA-256 fingerprint, at most 512 entries, reset when key rules change). It is a pure cache: it never changes results or retains raw request key names.
- Handlers own their mutable state (an open file, a buffer). No handler method suspends a Fiber, so a handler call is atomic with respect to other Fibers of the same thread. Across processes, `flock(LOCK_EX)` makes each write and each rotation atomic.
- Long-running workers: build one base logger at boot; derive one copy per job; call `close()` at shutdown. A closed file handler reopens lazily on the next record.

## File handling

`LogDirectory::at()` requires an absolute path without `..`, resolves it with `realpath()` once, and hands out only validated file names (letters, digits, `.`, `_`, `-`; no leading or trailing dot, no `..`, no Windows device names). `LogFile` then:

1. checks the directory still resolves to the canonical path, and that the target is not a symlink;
2. opens `a+b`, then compares `fstat()` of the handle with `lstat()` of the path (refusing links and swapped files on POSIX);
3. creates new and rotated files directly at the configured non-executable POSIX mode (`0640` by default);
4. locks, rotates if needed, writes the whole line (retrying partial writes) and unlocks.

Rotation is copy-then-truncate under the same lock: generations shift with `rename`, the file is copied into `name.1` created with exclusive-create (never following a link), the copy size is verified, and only then is the live file truncated. It works while other processes hold the file open and on Windows, where an open file cannot be renamed. A tailer sees a truncation rather than a rename.

## Failure model

Logging must not take the application down, and must not hide that it is broken. Every failing component yields a `HandlerFailure` carrying the component class and exception class. Exception messages are never copied into failures: arbitrary processor, formatter and handler messages can contain record data that pattern redaction cannot prove safe. A fixed generic reason is used instead. `FailurePolicy::Report` hands failures to a reporter (default: one line per failure on stderr) and continues; `FailurePolicy::Throw` throws `LoggingException` after every handler was tried. The reporter itself can never throw out of the logger.

## Performance notes

Discarded records cost one `isHandling()` call per handler. For accepted records the dominant cost is redaction of structured context; strings are gated by a single regex so text without any trigger skips the pattern set, and key classification is memoised. See `benchmarks/run.php` and the table in [docs/API.md](docs/API.md#benchmarks). No comparison with other libraries was measured, and none is claimed.
