# Changelog

All notable changes to this package are documented here.

## 0.2.1 - 2026-12-28

- Fix the distributed demo's Composer autoloader lookup when the package is installed under a consumer's `vendor/` directory.
- Add an integration regression that runs the demo from the installed package layout.

## 0.2.0 - 2026-12-27

- Apply the approved GouveaTech source-available license terms. The published 0.1.0 release remains under its original terms.
- Update the Composer install guidance and align development integration constraints to public Core `^0.2.1` and HTTP `^0.2.0`.
- No PHP API or runtime requirements changed.

## [0.1.0] - 2026-12-20

- Add a PSR-3 `Logger` with immutable scope (`with`, `withChannel`, `withTenant`, `withCorrelationId`, `withScope`), processors, per-handler levels and an explicit failure policy.
- Add the `Redactor`: key-based redaction at any depth, pattern-based redaction of free text, opt-in personal-data preset, bounded depth/items/nodes/string length, UTF-8 repair, exception normalisation without arguments.
- Add `TextFormatter` (control-character, line-separator and bidi escaping) and `JsonFormatter` (JSON Lines).
- Add `FileHandler`, `RotatingFileHandler`, `DailyFileHandler`, `StderrHandler`, `StreamHandler`, `InMemoryHandler` and `FilterHandler`; safe `LogDirectory`; `flock`-protected writes and copy-truncate rotation.
- Add `LogManager` channels, `CorrelationId` and the optional PSR-15 `CorrelationMiddleware`.
- Add optional Core `LoggingServiceProvider` and Multitenant `TenantLogger` bridge.
- Add injectable clocks (`SystemClock`, `FixedClock`), synthetic examples, security-focused tests, benchmarks and PHP 8.1 to 8.5 CI on Ubuntu and Windows.
- Harden failure reporting, record identity, sensitive field names and cross-field secret scrubbing; create files at their configured private mode without a broader permission window.
