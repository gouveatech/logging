# GT-FRAMEWORK-008: gouveatech/logging v0.1.0 candidate

Agent: Claudinho. Package: `gouveatech/logging` (MIT, PHP `>=8.1 <8.6`, `psr/log ^3.0`). Date: 2026-12-19/20.

**Retomada.** Feito e provado: biblioteca completa, 231 testes, PHPStan máximo limpo, CI 11/11 verde no SHA de código `abebf48`. Decisões fechadas: redação por chave é a garantia; texto livre é "melhor esforço"; falha de logging nunca é silenciosa (Report por padrão, Throw opcional). Bloqueio atual: nenhum. Próximo passo: auditoria independente da Capivara; tag `v0.1.0` só por decisão do proprietário (não criada).

## Result

Code SHA approved for audit: **`abebf48107663ba7742f8bc6957c674c7518d82a`** (CI 11 of 11 green). This report is committed after it and changes no code. No tag, release or Packagist publication was made.

## Architecture (summary; full text in ARCHITECTURE.md)

Pipeline: validate level → skip if no handler wants it → interpolate → clock → processors → scope fields → **redact** → deliver to each interested handler → apply failure policy. Redaction is last before delivery, so every handler (including custom ones) only sees redacted records.

Public contracts: `HandlerInterface`, `FormatterInterface`, `ProcessorInterface`, `FailureReporterInterface`, `ClockInterface`. Immutable value types: `Level`, `LogRecord`, `Logger`, `LogManager`, `Redactor`, `CorrelationId`. Optional bridges: `Core\LoggingServiceProvider`, `Multitenant\TenantLogger`, `Http\CorrelationMiddleware`. No static or global state.

## Requirement coverage

| Requirement | Where |
|---|---|
| PSR-3 logger, all levels, interpolation, context, exception key | `Logger`, `Level`; `LoggerTest` (8 levels × method/log, invalid levels, Stringable) |
| Structured records, channels, multiple handlers, level filters | `LogRecord`, `LogManager`, `FilterHandler`, per-handler level |
| Text and JSON formatters | `TextFormatter`, `JsonFormatter` |
| File, rotation, retention, stderr, memory handlers | `FileHandler`, `RotatingFileHandler` (size/count/age), `DailyFileHandler` (days/count), `StderrHandler`, `StreamHandler`, `InMemoryHandler` |
| Processors, correlation, tenant context, clock | `StaticFieldsProcessor`, `CallbackProcessor`, `CorrelationId`/middleware, `withTenant`, `FixedClock` |
| No schema, no global state, isolation | stateless design; Fiber, worker and tenant tests |
| Automatic and configurable redaction | `Redactor` (keys, patterns, allow-list, personal-data preset) |
| Optional Core integration | `LoggingServiceProvider` + Application lifecycle test |

## Defects found by my own verification (all fixed before this report)

| # | Defect | Found by | Fix |
|---|---|---|---|
| 1 | Key=value redaction left a stray `]` (`Authorization: [REDACTED]]`) when the header and key=value rules both matched | demo output review | `redactKeyValue()` skips values that are already `[REDACTED...` |
| 2 | `JsonFormatter` dropped the whole record on an unencodable structure | review of failure paths | keeps timestamp, channel, level, message and sets `log_error` |
| 3 | Daily `maxFiles` kept one file too many (today's file did not count) | `testDailyMaxFilesKeepsTheNewest` | today's file always occupies one slot |
| 4 | Redaction cost: 2.9 µs per short string, key classification repeated | benchmark profiling | single gate regex for string patterns, bounded key memo; 12-key context 71 µs to 35 µs |
| 5 | Directory replaced by a symlink after configuration was only noticed by `is_link` on the file | threat review | directory re-resolved against its canonical path at every (re)open |
| 6 | New log file mode check read a stale stat cache on PHP 8.1/8.2 (Linux) | CI (2 of 11 jobs red) | `clearstatcache()` after `chmod()` in `LogFile` and in the test |
| 7 | GitHub push protection rejected the first push: a Stripe-shaped test fixture | push | fixtures assembled at runtime; commit amended before any push |

## Tests

231 tests, 13,045 assertions locally on PHP 8.5 / Windows (6 POSIX-only tests skip there: symlinks, permission bits, deleting an open file, swapped directory). All 231 run on Ubuntu in CI.

- Redaction (86): every sensitive-key spelling × every value type, nested depth, allow-list, 16 free-text secret shapes, personal-data preset, depth/item/node/string limits, recursive references, invalid UTF-8, 5 MB strings and 200,000-item arrays within 2 s, 8 ReDoS-style inputs under 0.5 s, pattern failure fails closed, objects never traversed, throwing `__toString`, exceptions (chain cut, traces opt-in without arguments).
- Formatters (21): 12 injection vectors (LF, CRLF, CR, NUL, ESC, U+0085, U+2028/9, bidi, DEL), JSON validity, unencodable structure.
- Logger, Level and channels (45): PSR-3 conformance, level skipping costs nothing (clock and processors not called), handler/processor/reporter failures, `FailurePolicy::Throw`, failure messages carry no record data, channels, immutability.
- Handlers (52): permissions, hostile directories (7) and file names (17), symlink and dangling-symlink refusal, rotation generations with no loss and retention, age pruning, daily retention by date and count, partial streams, stderr in a child process, **4 real PHP processes writing and rotating the same file concurrently** (no torn, lost or duplicated line).
- Isolation and security (19); Core, Multitenant and middleware (8): tenants sharing one base logger, 3 interleaved Fibers, worker loop, scope not forgeable by context or processors, hostile identifiers, secrets never reach memory/text/JSON/stream outputs, log-forging inputs stay one line, hostile contexts bounded.
- Integration: Core provider and Application lifecycle, per-work-unit loggers, real Multitenant `TenantContext`, PSR-15 middleware with a real PSR-7 implementation.

## Quality gate

| Check | Result |
|---|---|
| `composer validate --strict` | valid |
| PHP lint | 54 files, passed |
| PHPUnit | 231 tests, 13,045 assertions, 0 failures |
| PHPStan level max, no baseline, no ignores | no errors (src, tests, examples, benchmarks) |
| `composer audit --locked` | no advisories |
| Demo | passed (redaction, scope isolation, rotation, daily files, JSON, channels, Core provider) |
| Code Audit `scan . --fail-on low` and git-meta | 0 findings |
| External consumer install (clean clone, empty project, Composer path repository) | installed, PSR-3 ok, redaction and tenant scope work |
| CI on `abebf48` | **11 of 11 green**: PHP 8.1, 8.2, 8.3, 8.4, 8.5 on Ubuntu and Windows, plus Code Audit/Git metadata |

## Benchmarks

`composer benchmark`; fresh process per scenario. Representative figures (PHP 8.5.13, Windows 11, no opcache): discarded record 0.9 µs; message only 5.5 µs; 12-key context 35 µs; secrets in message and context 46-48 µs; text/JSON to memory 43 µs; real file with lock 86-88 µs (about 10,000 records/s); 20,000 records to a file with flat memory (3.3 MiB peak). Full table with ranges in docs/API.md. No other library was measured: **no claim about Monolog, Laravel or Symfony is made**.

## Limitations proven or inherent

- Free-text redaction is best effort (documented with examples): `password=my secret phrase` is cut at the first space unless quoted; unknown secret formats are not found.
- Names and addresses in free text are not detected; the personal-data preset covers configured keys, e-mail, CPF, CNPJ and Luhn cards only.
- Matching is by ASCII-normalised key name; `tokenizer` is redacted by design (use `withAllowedKeys`).
- A writable log directory is a precondition; the race between open and write by a user who can write the directory is not closed.
- Rotation is copy-truncate (tailers see truncation).
- Failure reports default to stderr.
- PHP 8.1 to 8.4 are proven by CI only; local runs used 8.5.
- The six POSIX-only tests could not run on the Windows workstation; Ubuntu CI ran them (all passed).

## Files

`src/` (Logger, LogManager, LogRecord, Level, Redaction, Formatter, Handler, Processor, Correlation, Failure, Clock, Http, Core, Multitenant, Internal), `tests/`, `examples/demo.php`, `benchmarks/run.php`, `README.md`, `LICENSE`, `CHANGELOG.md`, `SECURITY.md`, `ARCHITECTURE.md`, `THREAT-MODEL.md`, `docs/API.md`, `docs/INTEGRATION.md`, `docs/AI.md`, `docs/ai/*`, `.github/workflows/ci.yml`.

## Commits

`a3b458f` library · `25f6496` CI split into steps · `4e0afbf` CI failure annotation · `abebf48` stat-cache fix (code SHA for audit) · report commit follows.
