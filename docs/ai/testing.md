# Recipe: testing code that logs

- `new Logger('test', [new InMemoryHandler()], clock: new FixedClock('2026-01-01T00:00:00+00:00'), failurePolicy: FailurePolicy::Throw)`.
- Assert on `records()`: level, interpolated `message`, redacted `context`, scope `extra`.
- File tests: create a temp directory, `LogDirectory::at($tmp)`, clean it up in `tearDown`, skip POSIX-only permission and symlink assertions on Windows.
- Use synthetic data only; never real tokens, even expired ones.
