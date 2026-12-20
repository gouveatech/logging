# GT-FRAMEWORK-008-RELEASE-FINAL — gouveatech/logging v0.1.0

> **Retomada:** Tag `v0.1.0` and the stable GitHub Release are published. Packagist registration is BLOCKED: the package does not exist there and needs the owner's Packagist account.
> **Decisions:** Tag on `3fecedc` (documentation-only after functional SHA `2ad6f4a`). Inventory not changed: the package is not recorded as published on Packagist before public homologation.
> **Next:** owner submits `https://github.com/gouveatech/logging` at Packagist; then run the public-consumer homologation (section 5).

## State: PUBLICADO NO GITHUB, BLOQUEADO NO PACKAGIST

## Release

| Item | Value |
|---|---|
| Tag | `v0.1.0` (annotated, identity Angelo Gouvea), commit `3fecedcaaf962095b7042e314e22dc6288011f14` |
| Release | https://github.com/gouveatech/logging/releases/tag/v0.1.0 (stable, not draft, not prerelease) |
| Functional SHA | `2ad6f4a7d98d7c9ef0f0dc7f81d4fc9ca67f334a`; the commits after it (`2867df0`, `3fecedc`) change only docs and the audit report (diff of `src`, `tests`, `composer*`, `.github`: empty) |
| CI | run `50621934610` on `3fecedc`: success (11/11) |
| Local gate on the tagged tree | composer validate --strict OK; lint 54 files; PHPUnit 238 tests, 13,087 assertions (7 skipped, POSIX-only/Core); PHPStan max OK; composer audit clean; demo OK |
| Code Audit / git-meta | 0 findings |

## Packagist

`https://repo.packagist.org/p2/gouveatech/logging.json` returns 404: the package is not registered (authorization, authentication and minify are). No Packagist token or login exists on this machine and the mission forbids asking for credentials. Registration is a one-time action by the owner: submit the repository URL at https://packagist.org/packages/submit (and keep the GitHub webhook so `v0.1.0` is indexed).

## Pre-check from a clean consumer (not the public homologation)

Because Packagist has no package yet, an isolated temporary project installed `gouveatech/logging:^0.1.0` through a VCS repository (tag, no `dev-main`, no path repository). Result: stable `v0.1.0` resolved to `3fecedc`, dist and source at that SHA, `composer audit` clean, PSR-4 autoload works; a run confirmed all eight PSR-3 levels, secret redaction in message, context and nested context, `tenant_id` and `correlation_id` scope, JSON file output with newline escaping, and refusal of an unsafe file name (`../x.log`). This does **not** replace the Packagist-only homologation, which remains pending, nor the Logging + Events + Core integrated consumer (Events is published by the other agent and Core has no public release in this check).

## Pending, after the owner registers the package

1. Confirm `v0.1.0` indexed at https://packagist.org/packages/gouveatech/logging.
2. Install only from Packagist, with `composer validate --strict` and `composer audit`; run the functional scenarios (handler failure, Core bridge, Multitenant bridge, correlation middleware).
3. Run the integrated Logging + Events + Core consumer with no hard dependency between the two libraries.
4. Record the package as published in the inventory. It was not edited now to avoid claiming Packagist publication and to avoid write conflicts.

## Limitations (unchanged)

Free-text redaction is best effort; names and addresses are not detected; a log directory writable by untrusted users is out of scope; rotation is copy-truncate; PHP 8.1–8.4 are proven by CI only. No benchmark comparison with other libraries is claimed.
