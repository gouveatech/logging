# Recipe: add a handler

1. Extend `GouveaTech\Logging\Handler\AbstractHandler`; implement `write(string $line, LogRecord $record): void`. The line is already formatted, single-line and redacted. Throw on failure; never swallow.
2. Override `close()` if you hold a resource; make `write()` reopen lazily so a closed handler recovers.
3. If you need a different payload (not a line), implement `HandlerInterface` directly and read only the redacted `LogRecord`. Do not log `$record->context` through another logger that has a different redactor.
4. Tests: use `InMemoryHandler` as the reference, add a failure test with `CollectingFailureReporter`, and assert that a secret under a sensitive key never appears in your destination.
