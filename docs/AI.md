# Guide for coding agents

This package writes application data to log destinations. Treat redaction and file handling as security boundaries.

1. Put secrets only in **context** under a sensitive key (`password`, `token`, `api_key`, `authorization`, `cookie`, `secret`, ...). Never interpolate a secret into the message string; free-text scanning is best effort.
2. Never pass request objects, user entities or response bodies as context hoping they are summarised. Objects are not traversed (`[object Class]`); pass the specific scalar fields you need.
3. Build loggers once at bootstrap. Derive per request/job with `with()`, `withTenant()`, `withCorrelationId()`, `withScope()`; each returns a new immutable logger. Never store a derived logger in a static property, singleton or cache.
4. Derive the tenant from trusted resolved state (for Multitenant use `TenantLogger::forContext`). Do not pass a raw header or request field to `withTenant()` without validating it as a tenant you know.
5. File handlers take a `LogDirectory` and a plain file **name**. Do not build paths from user input, do not accept absolute paths for names, and do not suppress `InvalidLogPathException`.
6. Use one `Redactor` for every channel. Extend with `withSensitiveKeys()`, `withPattern()`, `withPersonalData()`; never weaken by removing patterns. Use `withAllowedKeys()` only for exact, known-harmless keys.
7. Choose `FailurePolicy` explicitly in services: `Report` for runtime, `Throw` in tests. Do not catch and ignore `LoggingException`.
8. Do not catch exceptions from handlers to hide them; failures are already reported by the logger.
9. Do not add a handler that writes before redaction, calls `LogRecord` fields it was not given, or formats multiple lines per record. Extend `AbstractHandler` and implement `write()`.
10. Run `composer check`. Add a regression test for every change to redaction, formatters, file handling or scope, with synthetic data only.

See [ai/](ai/) for task recipes.
