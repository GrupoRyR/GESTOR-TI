# Feature: ux-delivery-kanban (trash icon, delivery and deployment dates, collapsible cards, four-stage kanban)

Status: requested by the user on 2026-11-20 · Phase 1 approved 2026-11-20, Phase 2 implemented · Engram mirror: `odd/ux-delivery-kanban/tasks` (project `tracker_apps`)

## Objective

Three UX changes to the app detail page and its corrections list:

1. Delete: one trash icon (no "Más" menu), a confirmation dialog, and the page stays where it was after deleting.
2. Dates: a delivery date (set by the assignee, for example a developer) and a separate deployment date (set by an admin).
3. Collapsible Resumen, Detalle and Módulos (modules: a collapsible list plus one "Añadir módulo" button), and a kanban of corrections and novedades with four columns: sin empezar, iniciada, en revisión, desplegada.

## Decisions already taken

- `desplegada` = status `done`; sin empezar, iniciada and en revisión = status `pending`. `status` pending/done keeps its meaning: the Panel API (contract `tracker-panel-correcciones` 1.0.0) filters and completes by it and MUST NOT change. `stage` is a new column kept consistent with `status`.
- Board cards move by dragging only (earlier decision of `corrections-and-board-drag.md`); add control on top; compact controls (44 px touch, 36 px mouse); mockup approval before code.

## Mockup (Phase 1)

Private Artifact: https://claude.ai/artifact/H5NNLsT3nmS7c57EfvEMok (real compiled CSS of release `app-C0wzNE4R.css`, theme, width and role switches). Mock-only CSS lives in the artifact (`mock.css`); class names use the app's `t-*` prefix so Phase 2 can port them to `resources/css/tracker.css`. No new color or opacity: only existing `--g-*` tokens, so the contrast already measured for them holds (new text/background pairs: none; the danger ink is the existing `--g-crit` used by `.t-danger`). Not verified in the mockup: real touch, Safari/iOS, screen reader, the drag with a real finger.

## Proposed design

- **Trash**: an icon button (`.t-trash`, 44/36 px, `--g-crit` ink, `aria-label` names the item) replaces "Más" + "Eliminar…". With JavaScript it opens ONE native `<dialog>` per page that names the item (Cancelar / Eliminar). Without JavaScript the same button is a form control that opens the current two-step confirmation inline (the existing `.t-confirm-wrap`). Same for modules (rename pencil and trash per row).
- **Stay in place**: the delete redirect goes to the anchor of the neighbour item (`#correccion-<id>` of the next one, else the previous one, else the list heading), and a small script restores `scrollY` from `sessionStorage` as a second layer. No-JS fallback is the anchor.
- **Dates**: `delivery_date` and `deployed_date` (nullable DATE). Delivery editable by the item's assignee or an admin; deployment only by an admin; readers see both. "Entrega vencida" pill when the delivery date has passed and the stage is not desplegada. Changes go through the model so the audit log records them.
- **Collapsibles**: native `<details>`/`<summary>` (no JS needed), closed by default, one-line preview in the summary (progress and priority; field count; module names). Modules: list of existing ones with rename and delete icons, one "Añadir módulo" button that opens the add form.
- **Kanban**: a `Lista | Tablero` switch on the Correcciones card (links, no JS). Columns Sin empezar, Iniciada, En revisión, Desplegada, each captioned with its status (pendiente / hecha). Drag reuses the pointer-event logic of `resources/js/board-drag.js` and `board.js` (mouse 6 px, touch 300 ms hold, ghost, ring on the target, Escape cancels). Readers cannot drag.

## Rules for Phase 2

- `stage` ∈ `sin_empezar`, `iniciada`, `en_revision`, `desplegada`; `desplegada` ⇔ `status = done`. Existing rows: pending → `sin_empezar`, done → `desplegada` (migration backfill).
- Web or Panel API complete → `desplegada` (+ `status` done, existing behavior); reopen → `en_revision` (+ `status` pending). Moving a card by drag to desplegada completes it (same code as complete); dragging out of desplegada reopens it into the target stage.
- Panel API behavior, response shape and its tests stay untouched (`tests/Feature/Api/PanelApiTest.php` must pass without edits). The API does not expose `stage` or the dates in 1.0.0.
- Audit entries for stage and date changes through the existing audit code (`Auditable`, `CorrectionObserver`, `AuditTimeline` labels).

## Tasks

- [x] T1 Migration and model: `stage`, `delivery_date`, `deployed_date` on `app_corrections`, backfill, consistency inside `complete()`/`reopen()`/`moveToStage()`, audit labels. Tests first (model, migration, audit). Not tested on MariaDB unless one is available.
- [x] T2 Endpoints and requests: move stage (drag), set delivery date, set deployed date with the ability rules above; limiter, CSRF, ids looked up inside the app. Feature tests per role.
- [x] T3 Trash icon, confirmation dialog, no-JS fallback, redirect to the neighbour anchor + scroll restore (corrections and modules). Tests of the redirect target and the markup (CSP-safe, ids unique).
- [x] T4 Collapsible Resumen, Detalle and Módulos with the single "Añadir módulo" button. View tests.
- [x] T5 Kanban view and drag script (reuse `board-drag.js`); node tests for any new pure logic; CSS ported from the mockup.
- [x] T6 README and docs, independent read-only review (max 2 correction rounds), `composer test`, `pint --test`.

## Open questions (for the user)

1. Delivery date: may any user who can `update` the app set it, or only the item's assignee and admins (as in the mockup)? An item with no assignee: admins only?
2. When a card is dragged into Desplegada, fill the deployment date with today (editable) as the mockup does, or leave it empty for the admin?
3. "Entrega vencida" pill: wanted, or leave it out?
4. Keyboard-only users: the app board has no menu fallback by decision. For corrections, keep "Marcar completada" / "Reabrir" in the list view as the non-drag path (reopen → en revisión), and accept that moving between sin empezar / iniciada / en revisión needs a pointer? Or add a small "Etapa" select in the list view?
5. Should the Panel API expose `stage` and the dates later (contract 1.1.0, additive)? Out of scope now.

## Delivery

Work-unit commits on the task branch only; no push, no merge; nothing deployed.

## Progress and next step

2026-11-20: Phase 1 done: mockup published and this document written. Next: wait for the user's approval of the mockup (via the coordinator) and the answers above, then Phase 2 (T1 first).

2026-11-20 Phase 2: user answers: delivery date = assignee or admins (nobody assigned: admins only); drag into Desplegada fills the deployment date with today; the overdue pill is shown; the list keeps Marcar completada / Reabrir as the non-drag path; the Panel API does not expose stage or dates. Commits: d876be5 (T1), d86c236 (T2), b606141 (T3-T5), 29983e8 (README), plus the audit-history fix. Independent review: no blocker or major; minor findings: completed/reopened history now shows the stage and deployment date (fixed), complete() and the API leave the deployment date empty (kept: only the drag fills it), the neighbour anchor after a delete is chosen by status not stage. Not verified: a real browser (dialog, drag, touch, scroll restore), MariaDB, screen reader, contrast of the new rules (existing tokens only).
