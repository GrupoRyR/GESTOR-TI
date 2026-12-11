# Gestión TI name and heartbeat window (GTI-NAME)

## Objective

Show the app's new name «Gestión TI» wherever users or readers see it, and move the Gestión IA hub heartbeat window to
Monday to Friday, 06:00 to 17:00 Bogotá (user decisions, 2026-12-11).

## Scope

- Visible copy that names the app: Blade views, e-mail subjects and bodies, JS-visible strings, console messages.
  «el Tracker» becomes «Gestión TI» with no article («dentro de Gestión TI», «un administrador de Gestión TI»).
- Docs: `README.md`, `docs/**`, `odd/tasks/**` prose and headings; one changelog line in `docs/gestion-ia-api.md`.
- `config/gestion_ia.php` `bridge_heartbeat`: `from` 06:00, `until` 17:00, days 1-5, America/Bogota.

## Constraints

- No identifier changes: classes, routes, route names, URLs, tables, columns, config keys, env names, API fields,
  mail `kind`, the `X-Tracker-*` headers, contract names, office id `tracker`, repo name GrupoRyR/GESTOR-TI.
- `config/app.php` (`APP_NAME` default), `phpunit.xml` and `.env*` stay as they are: production takes the name from the
  server's `.env`, handled by the coordinator with the user. Screens that print `config('app.name')` follow that value.
- Code comments are not visible copy and keep «Tracker».

## Checklist

- [x] T1 Heartbeat window 06:00-17:00: tests first (05:59 out of hours, 06:15 alert after silence since 06:00, 17:00
  end), config, contract 1.5 docs. Route: inline.
- [x] T2 Visible app name in views, e-mails, widget and console copy, with the tests that assert it. Route: inline.
- [x] T3 Docs rename (README, docs, odd tasks) and the API changelog line. Route: inline.

## Acceptance criteria

- `php artisan test --exclude-group mysql` green.
- `git grep -n -E "el Tracker|Tracker Apps" -- resources app README.md docs` leaves only identifiers or history.

## Progress

- 2026-12-11: branch `chore/gestion-ti-name` from 454fd17. Commits recorded in the final report of the task.
- T1 `cc69a02`: heartbeat tests RED (3 failures on 08:00/18:00 config), GREEN after the config change (18 passed).
- T2 `6cbb71e`: copy tests RED (4 failures), GREEN after the copy change; JS widget tests 116 passed.
- T3 `407f46e`: README and docs rename, API changelog line.
- Full suite `php artisan test --exclude-group mysql`: 3348 passed. Pint on the changed PHP files: passed.
- Left as is: `config/app.php`, `phpunit.xml` (`APP_NAME` «Implementación de Apps» in tests), `.env*`, code comments
  and the older `odd/tasks` documents (history).
- Coordinator follow-up: the fallback defaults `BridgeHeartbeat::FROM` / `UNTIL` now match the config (06:00 / 17:00).
