# GT-FRAMEWORK-008-RELEASE-FINAL — gouveatech/logging v0.1.0

> **Retomada:** Tag `v0.1.0`, stable GitHub Release and Packagist registration are done; public-consumer homologation passed (section "Public homologation").
> **Decisions:** Tag on `3fecedc` (documentation-only after functional SHA `2ad6f4a`). The consolidated inventory update belongs to the other agent, after both packages are confirmed.
> **Next:** none for Logging; the integrated Logging + Events + Core consumer is the other agent's task.

## State: APROVADO, PUBLICADO E HOMOLOGADO

## Release

| Item | Value |
|---|---|
| Tag | `v0.1.0` (annotated, identity Angelo Gouvea), commit `3fecedcaaf962095b7042e314e22dc6288011f14` |
| Release | https://github.com/gouveatech/logging/releases/tag/v0.1.0 (stable, not draft, not prerelease) |
| Functional SHA | `2ad6f4a7d98d7c9ef0f0dc7f81d4fc9ca67f334a`; the commits after it (`2867df0`, `3fecedc`) change only docs and the audit report (diff of `src`, `tests`, `composer*`, `.github`: empty) |
| CI | run `50621934610` on `3fecedc`: success (11/11) |
| Local gate on the tagged tree | composer validate --strict OK; lint 54 files; PHPUnit 238 tests, 13,087 assertions (7 skipped, POSIX-only/Core); PHPStan max OK; composer audit clean; demo OK |
| Code Audit / git-meta | 0 findings |

## Public homologation (Packagist only)

Packagist: https://packagist.org/packages/gouveatech/logging lists `v0.1.0` with source and dist reference `3fecedcaaf962095b7042e314e22dc6288011f14`, equal to the tag. (The earlier 404 was resolved by the owner's registration.)

An isolated temporary project ran `composer require gouveatech/logging:^0.1.0 gouveatech/core gouveatech/multitenant gouveatech/http` with no path, VCS, `dev-main` or alias. Installed: logging, core, http, multitenant all `v0.1.0` stable, plus `psr/log 3.0.2`, nyholm/psr7 1.8.3 and PSR interfaces; every package is a zip dist. `composer audit`: no advisories. That first throw-away consumer had no project description, so `composer validate --strict` reported the consumer-manifest warning. A separate clean consumer with a description then installed `gouveatech/logging:^0.1.0` from Packagist using Composer 2.11.4: `composer validate --strict` passed, `composer audit --locked` found no advisories, the lock source/dist ref matched the tag, and the vendor autoloader loaded Logger and `Psr\Log\LoggerInterface`. The functional script passed 15 of 15 checks:

PSR-3 interface and eight levels, unknown level rejected; secrets absent from message, context, nested context and cookie; text file (one line per record, token redacted), JSON file, rotation (current file plus 3 generations), daily file; a failing handler is reported without stopping the next handler and `FailurePolicy::Throw` raises `LoggingException`; tenant isolation on one base logger (`t1`, `t2`, none); Multitenant bridge (`text:acme`); correlation middleware (valid id propagated, too-short id replaced by a generated one); Core `LoggingServiceProvider` with two work units (`one`, `two`) and shutdown.

Note: a CRLF request id cannot reach the middleware because the PSR-7 implementation rejects it first. No defect was found, so no code, tag or test changed.

## Integrated public homologation

The separate Capivara consumer installed `gouveatech/logging v0.1.0`, `gouveatech/events v0.1.0`, and `gouveatech/core v0.1.0` exclusively from stable Packagist ZIP distributions. The `source` and `dist` refs for each matched its published tag. `composer validate --strict` passed and `composer audit --locked` found no advisories.

The combined integration passed: Core resolved separate scoped event listeners for `tenant-a` and `tenant-b`; Events preserved event identity and resolved the active scoped listener; each listener wrote through the Core-registered PSR-3 logger with the matching tenant and correlation ID; a synthetic API-token sentinel was redacted before the handler. Events does not declare Logging as a runtime dependency, and Logging does not declare Events as a runtime dependency.

The full integration evidence is in `events/docs/mission/GT-FRAMEWORK-009-RELEASE-FINAL.md`. The consolidated inventory is updated at `docs/inventario/CATALOGO-APLICATIVOS-GOUVEATECH.md`; there are no remaining public-homologation items for this release mission.

## Limitations (unchanged)

Free-text redaction is best effort; names and addresses are not detected; a log directory writable by untrusted users is out of scope; rotation is copy-truncate; PHP 8.1–8.4 are proven by CI only. No benchmark comparison with other libraries is claimed.
