# panel-api

Status: PHASE 2 implemented locally (design approved 2026-11-20; one picture per item) · ticket `20261120-panel-004` · Engram mirror: pending (not written)

## Objective

Token-authenticated HTTP API for the Panel to create, list, complete and reopen items (`correccion`/`novedad`) of its app in the tracker. Contract and decisions: `docs/panel-api.md`.

## Tasks

- [x] T-API-1a Design doc `docs/panel-api.md` (route: inline, one new doc; evidence: this commit)
- [x] T-API-1b Migrations (external_ref + unique, completion_note, audit actor_label)
- [x] T-API-1c Token middleware, config, token command
- [x] T-API-1d Controller, requests, routes, audit context/observer changes
- [x] T-API-1e Tests, security review (max 2 rounds), verification (`composer test`, pint)

## Verification (phase 2)

- `composer test`: 2819 tests, 2818 passed, 1 skipped. `pint --test` on the changed files: passed.
- MariaDB 10.11 is not available locally: the migrations were NOT run on MariaDB (SQLite only).
- Independent read-only security review: one round, 0 blocking findings; fixed the failed-auth lock (a valid token is never blocked), the 405 error shape and the `details` max rule.

## Open items

- `TRACKER_APPS` host: set `TRUSTED_PROXIES` to the real proxy, `PANEL_API_APP_CODE`, `PANEL_API_TOKEN_HASH` (from `php artisan panel-api:token`). Not done here (no `.env*`, no deploy).
- Web UI shows no name for API-made items; the admin activity screen shows channel `api` as "Otro" and actor "Sistema" (both outside this task's surfaces).
- Engram mirror pending.
