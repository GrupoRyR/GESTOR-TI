# gestion-ia-bridge-changes

Status: DONE on the branch, waiting for review (decision T2 approved by the user 2026-12-11, work accepted for Tracker the same day) · branch
`feat/gestion-ia-bridge-changes` · Engram mirror: pending (Engram not available to the agent)

## Objective

Make the hub ↔ Gestión IA bridge feel near-instant. A resident hub process (the «vigía») polls a cheap route every
20–30 s and runs the existing bridges only when something changed. The Tracker records an append-only event per change
the hub cares about, answers counts and an opaque cursor, and e-mails the owner when the hub stops calling.

Source: hub study `investigaciones/20261210-comunicacion-instantanea-y-telegram.md`, sections «Ruta rápida», 2.2, 2.4, 4
and 5. Contract `despliegues-gestion-ia`, additive minor 1.5.0 (the hub coordinator writes the contract file).

## Scope

- Append-only table `gestion_ia_bridge_events` (id, type, created_at), written in the same DB transaction as the change.
- Types: `marks` (owner «Hecho»), `requests` (any request move not made by the bridge), `answers` (a requester message),
  `checks` (a check failed or put back to pending).
- `GET /api/v1/gestion-ia/bridge/changes?after=<cursor>`: bridge token, HTTPS, own limit of 10 a minute per token,
  counts only, ETag / `304`.
- Daily pruning of events older than 30 days.
- Heartbeat: one e-mail to the owners per outage when `/changes` is silent for 15 minutes in working hours.
- Docs (contract 1.5 section, changelog, README) and feature tests.

Out of scope: hub files and the hub contract file, Telegram, the vigía, removing request forms, deploys, merges into
main, `public/build`.

## Constraints

- Responses carry counts and the cursor only: no texts, names, e-mails or refs.
- No new secret or `.env` value; config defaults live in code (`config/gestion_ia.php`).
- Existing routes unchanged; the 60/min bucket of the other bridge routes is untouched by `/changes` and vice versa.
- Edit surfaces as listed in the brief; anything else is reported, not edited.

## Tasks

| ID | Task | Route | Status |
|----|------|-------|--------|
| BC1 | Events table, model, factory, emission points (marks, requests, answers, checks) in the same transaction, no emission for bridge moves, daily pruning, MariaDB schema test | agent | done |
| BC2 | `GET /bridge/changes`: cursor, reset rules, capped counts, ETag / 304, own 10/min limiter, privacy; docs section 1.5 | agent | done |
| BC3 | Heartbeat: last `/changes` call stored on the token, scheduled check every 5 minutes, one e-mail per outage in working hours, re-arm; docs | agent | done |
| BC4 | Dedicated outbox kind `gia_bridge_silent` for the heartbeat e-mail (coordinator, before review); check DB constraints and filters on `kind` | agent | done |

## Decisions

- Bridge moves (actor `bridge`) emit nothing: the hub made them and already knows. Every other actor emits, including
  `deployment` (a coordinator's record that delivers a request): over-counting is harmless.
- The cursor is the id of the newest event that is at least 10 s old (settle time, raised from 5 s after review), so an event written by a transaction
  that commits a moment after a later one is not skipped. Counts cover `after < id <= cursor`.
- Pruning never removes the newest event, so the cursor never goes back.
- The heartbeat e-mail has its own outbox kind `gia_bridge_silent` (coordinator's request before review; it first reused
  `gia_escalation`). `outbound_emails.kind` is a `string(32)` with no enum or check, so no migration: only
  `OutboundEmail::KINDS` gates it.
- The heartbeat counts only silence inside working hours: at the start of the window the 15 minutes start again.

## Acceptance criteria

- Every cursor case answers as specified: no `after`, valid, malformed, unknown, ahead, pruned; counts capped at 1000.
- `ETag` is the quoted cursor; a matching `If-None-Match` gets `304` with no body.
- `/changes` has its own 10/min bucket; calls to it do not consume the 60/min bucket and the other way round.
- Each event type is written in the change's transaction, and a rolled-back change leaves no event.
- No event for a bridge move.
- The answer has exactly `cursor`, `reset` and `changes` with four integers.
- `gestion-ia:bridge-events-prune` deletes events older than 30 days, keeping the newest; scheduled daily.
- Heartbeat: nothing before the first `/changes` call; one e-mail per outage in working hours; nothing out of hours; a
  new call re-arms it.

## Checks

- `php artisan test --exclude-group mysql`
- `php artisan test --filter BridgeChanges` and the other new test classes
- `vendor/bin/pint --test` on the changed PHP files
- `php artisan route:list --path=gestion-ia/bridge`
- `php artisan schedule:list`
- MariaDB 10.11: the CI job `mysql` (`MariaDbSchemaTest`), not available locally.

## Impacto

- Contract `despliegues-gestion-ia`: additive minor 1.5.0 (one new bridge route, a heartbeat e-mail). Nothing of 1.0–1.4
  changes; existing routes, limits and answers stay the same.
- No other app or contract. The hub's vigía (study phase 3) is the only consumer.
- Database: one new table and two nullable columns on `gestion_ia_tokens` (migrations run at the next deploy).
- Schedule: two new entries (pruning daily, heartbeat every 5 minutes).
- Mail: a new e-mail to the owners (every Admin) only after the hub has called `/changes` at least once.

## Progress

- 2026-12-11: feature doc created; branch `feat/gestion-ia-bridge-changes` from eafcb2f.
- 2026-12-11 BC1: events table, emission points and pruning, test first (`GestionIaBridgeEventsTest` RED on the missing classes, then 17 green).
- 2026-12-11 BC2: `GET /bridge/changes` with its own limiter bucket, settle time, capped counts and ETag, test first (`GestionIaBridgeChangesApiTest` RED with 404 on all 31, then green); docs «Change feed (contract 1.5)».
- 2026-12-11 BC3: heartbeat (`changes_seen_at` / `silence_alerted_at` on the token, `gestion-ia:bridge-heartbeat` every 5 minutes, e-mail kind `gia_escalation`, changed to `gia_bridge_silent` in BC4), test first (`GestionIaBridgeHeartbeatTest` RED on the missing notifier and columns, then 16 green).
- 2026-12-11 checks: `php artisan test --exclude-group mysql` 3341 passed; pint passed on the changed files; route and schedule lists show the new route and commands. Untested: MariaDB (CI job `mysql`), a real Graph e-mail, the real vigía.
- 2026-12-11 BC4: dedicated outbox kind `gia_bridge_silent` for the heartbeat e-mail, test first (RED on the missing constant, then green). No DB constraint on `kind`, so no migration.
- 2026-12-11 BC5: `gia_bridge_silent` in `gestion-ia:recipients` (owner row) and in `mail:preview gia-bridge-silent` (invented time, reads no token, event or user), test first (RED: 4 failures, then green).
- 2026-12-11 review fixes (PR 60): a reset answer is never a `304` (If-None-Match honored only without reset); settle time raised to 10 s; `BridgeEvents::record()` documents the late-in-the-transaction invariant. Test first (RED: 5 failures, then green).
