# Threat model

Assets: secrets and personal data present in application data; integrity of log files; availability of the application; isolation between tenants, requests and workers.

Trust: application code and its configuration are trusted. Anything arriving from clients (headers, bodies, identifiers, usernames, file names derived from input) is untrusted. The log directory is trusted only if untrusted users cannot write to it.

## Threats and mitigations

| Threat | Mitigation | Evidence |
|---|---|---|
| Secret in structured context | Sensitive keys replaced whole at any depth (any value type, including objects and arrays) before any handler | `RedactorTest`, `IsolationAndSecurityTest::testNoSecretReachesAnyDestinationInAnyFormat` |
| Secret in free text | Pattern scan: bearer, JWT, URL credentials, `key=value`/JSON pairs, auth/cookie header lines, PEM private keys, known token formats, user patterns. A pattern failure replaces the text with `[UNREDACTABLE: pattern failure]` | `RedactorTest` data providers |
| Secret added by a processor or scope | Redaction runs after processors and scope | `LoggerTest`, `IsolationAndSecurityTest` |
| Secret in an exception | Message redacted, previous chain bounded, traces opt-in and without arguments | `RedactorTest` |
| Secret in a failure report | Failure reasons are redacted, escaped and never include record data | `LoggerTest::testFailureMessagesNeverCarryRecordData` |
| Log injection (CRLF, ANSI, NUL, U+0085, U+2028/9, bidi) | Text escapes them; JSON encodes them; formatter output with an extra line break is refused | `FormatterTest`, `FileHandlerTest::testFormattersMayNotSpanLines` |
| Forged tenant or correlation id | Scope fields are validated, stored in `extra`, applied last, and cannot be set from call context | `IsolationAndSecurityTest` |
| Oversized or recursive context | Depth, items, nodes, string and message limits; recursion terminates | `RedactorTest`, `IsolationAndSecurityTest::testHostileContextsAreBoundedEndToEnd` |
| ReDoS | Bounded quantifiers, input truncated before scanning, regex failure fails closed | `RedactorTest::testHostileStringsDoNotCauseCatastrophicBacktracking` |
| Malformed objects | Objects are not traversed; `__toString` is guarded; anonymous classes and closures print as `[object ...]` | `RedactorTest` |
| Path traversal | Handlers accept file names only; directory absolute, no `..`, canonicalised once | `FileHandlerTest` |
| Symlink escape | Link at the file refused before and after open; directory re-verified at open; rotated generations use exclusive-create | `FileHandlerTest` (POSIX cases run on Ubuntu CI) |
| Torn or interleaved lines, lost lines in rotation | `flock` per write and rotation; partial writes retried; copy size verified before truncation | multi-process tests |
| World-readable logs | New files `0640`, directories created `0750` (POSIX) | `FileHandlerTest` |
| Disk full, unwritable target, broken handler | Reported per `FailurePolicy`; other handlers still receive the record | `LoggerTest`, `FileHandlerTest` |
| Cross-request leakage | Immutable loggers, no static state; scope lives in the request's copy | Fiber and worker tests |

## Limits that remain (not defects)

- **Free text is best effort.** A secret the patterns do not recognise, inside a message or inside a non-sensitive key, is written. A value such as `password=my secret phrase` in text is cut at the first whitespace unless quoted. Put secrets in context under a sensitive key.
- **Key matching is by normalised name.** Keys are lower-cased and stripped of everything but ASCII letters and digits before matching. `tokenizer` is redacted on purpose (it contains `token`); use `withAllowedKeys()` to exempt a harmless key. Names in other scripts need `withSensitiveKeys()`.
- **Personal data** is protected only for configured keys and the opt-in patterns (e-mail, CPF, CNPJ, Luhn cards). Names and addresses in free text are not detected.
- **Log directory permissions are the operator's job.** If an attacker can write to the directory they can race the open (a replaced directory or file is detected at open time, not between open and write) or fill the disk.
- **Exceptions carry file paths and (with traces enabled) call paths.** Do not enable traces in logs that leave your trust boundary.
- **`Stringable` objects are rendered** through `__toString()` (guarded, truncated, redacted) because PSR-3 interpolation requires it; a `__toString()` with side effects will run.
- **Rotation is copy-truncate.** A file tailer sees truncation; a reader can observe a line moving between `name` and `name.1`, never a torn line.
- **Failure reports go to stderr** by default. Under PHP-FPM this is the error log; replace the reporter if stderr is discarded.
- **A malicious or buggy custom handler** receives redacted data but can still write it anywhere or fail to enforce single-line output (built-in handlers extend `AbstractHandler`, which does).
- Time comes from the injected clock; the system clock can be wrong or changed.
