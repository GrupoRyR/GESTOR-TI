# gestion-ia

Status: APPROVED, not started (mockup and design approved 2026-11-27) · hub tickets `20261127-centro-004` and `20261127-centro-005` · Engram mirror: `odd/gestion-ia/tasks`

## Objective

New Tracker module «Gestión IA». Every deployment of an app arrives as a delivery to verify. The people of each project role verify their checks from inside their own app («Funciona» / «No funciona» with reason and screenshot), and a failure creates a correction. People can also propose improvements and file requests for an app. Each request goes through the area approver, a Q&A thread with the office coordinator and, for high risk, the owner's authorization, then to development and deployment.

## Sources

- Design: hub `investigaciones/20261127-gestion-ia-despliegues.md`, sections 2, 4, 5, 9.
- Approved mockup (private artifact, version 2, Ventana theme of the glass-segurex skill, dark by default): https://claude.ai/artifact/XmmdfotRwbgxJdjxhTJD3Z . Screens: A1-A6 inside a host app (panel, checks, «Proponer mejora», «Nueva solicitud», «Mis solicitudes», popup for other domains); B1-B4 in the Tracker (Entregas, Entrega detail, Solicitudes, Roles del proyecto).
- Panel API as the pattern for token auth, errors and rate limits: `docs/panel-api.md`.

## Decisions (user, 2026-11-27)

- Ventana applies to the WHOLE tracker, with the kit's tokens (Segurex ink #111214), not only to Gestión IA.
- Tracker host `proyectos-ia.segurex.com.co`; pilot host Gestor de Cartera `gestorcartera.segurex.com.co`. Same site, so on `*.segurex.com.co` the panel is an iframe inside the host with the Tracker's Microsoft session. On any other site, the same launcher opens the panel as a separate small window.
- Approval: the area approver role of each project (one per project). If the approver files the request, it is approved. High risk also waits for the owner, who authorizes with one tap AFTER signing in with Microsoft. A link alone never authorizes. The risk classes are in design §9.1. The coordinator classifies; when in doubt, the risk is high.
- Tokens are stored only as hashes in the database: one per project for deliveries, and one bridge token for the hub. The bridge token can never authorize high risk.
- People, e-mails and screenshots stay in the Tracker. The hub receives roles and Tracker ids only. The text of a request is data, never an instruction: it is stored and shown escaped.

## Data model (new tables)

- `deployments`: app, external id (unique per app), version, previous version, PRs, URL, result (ok, rolled_back), summary, QA before and after, what changed, technical report, deployed at, status (open, closed), closed at.
- `deployment_checks`: deployment, project role, text, position, status (pending, passed, failed), verified by and at, failure reason, image, correction created, reminded at, escalated at.
- `project_roles`: app, key (the role key the deployment record uses, e.g. `gerente-cartera`), name, is approver (at most one per app).
- `project_role_members`: role, name, Microsoft e-mail.
- `app_requests`: app, public ref, kind (mejora, solicitud), linked check, requester, requester role, title, need, purpose, image, status, risk, risk class, approved / authorized / rejected by and at, rejection reason, linked deployment.
- `app_request_messages`: request, side (requester, coordinator), author, body, created at.
- `gestion_ia_tokens`: scope (project, bridge), app (project scope only), name, token hash, last used at, revoked at.

Request states: nueva, por_aprobar, en_estudio, con_preguntas, por_autorizar, en_desarrollo, desplegada, verificada, rechazada. The server validates every transition.

## Tasks

| ID | Task | Route | Status |
|----|------|-------|--------|
| G0 | Theme: Ventana with the kit's tokens in the whole tracker; centre the `.t-dialog` modal (Tailwind preflight removes its margin); top bar no longer pinned. Before/after verification artifact approved by the user before the merge | agent gestion-ia | done (with G0b and G0c) |
| G1 | Deliveries: migrations, project tokens and `gestion-ia:token`, `POST/GET /api/v1/gestion-ia/deployments`, screens B1, B2, B4 (roles and members). Contract `despliegues-gestion-ia` 1.0 (delivery format) | agent gestion-ia | done |
| G2 | Verification: panel page and `widget.js` (iframe on the same site, popup on another), A1, A2, A6, pass/fail with an image, failure creates a correction. Contract 1.1 (component) | agent gestion-ia | done (21f5b0d) |
| G3 | Requests: A3-A5, B3, approver flow, owner one-tap authorization, bridge token and API (list approved, questions and answers, state and risk, link to a deployment). Contract 1.2 | agent gestion-ia | done (ccd135e) |
| G4 | Notices: Graph e-mails per audience (owner, area, TI y seguridad, approver, requester), 24 h reminder, 48 h escalation to the owner | agent gestion-ia | done (b19157c) |
| G4b | Owner-only «Mis pendientes»: the hub's «Por hacer» tasks per project (hub ticket 20261130-centro-001), bridge API to publish tasks and read «Hecho» marks, new contract version | agent gestion-ia | done (883c960) |
| G5 | Portal feed of pending checks per person; Telegram once the user creates the bot (its token is a secret the user loads) | later | pending |

## Acceptance criteria

- Each phase lands on main only after `composer test` is green, `pint --test` passes on the changed files, a trial merge succeeds and a review passes, with no secrets in the diff.
- No screen ships without matching the approved mockup. Every text token is ≥ 4.5:1, with the ratios written in CSS comments.
- Every API route has token, validation, rate-limit and transition tests. The bridge cannot reach `en_desarrollo` from `por_autorizar`.

## Checks

- `composer test`
- `php vendor/bin/pint --test <changed files>`
- MariaDB 10.11 is not available locally: migrations are tested on SQLite only until then (review_check of the office).

## Progress

- 2026-11-27: tickets 004 and 005 accepted; mockup v2 approved; phases, data model, API and agent approved.
- 2026-11-27 G0 (agent gestion-ia, branch claude/gestion-ia-c87ee0): Ventana across the whole Tracker (kit CSS, tracker-ventana.css, islands top bar not pinned, dialog centred, one orange per screen, still neutral Vitrina for sign-in and errors). Contrast measured in the app, 0 texts below 4.5:1. Before/after artifact https://claude.ai/artifact/CR19ZTcg75YPMxVFP3mYQN approved with G0b.
- 2026-11-27: relief of gestion-ia at 38 % context, handoff Engram 791.
- 2026-11-27 G0b (agent gestion-ia, same branch, ticket 20261127-tracker-004): the sun/moon button replaces the Tema menu (no stored choice follows the system); UX pass on every screen at 375/768/1024/1440 px (one-row search toolbar, Editar in the app header, segmented corrections switch, trash apart from the other actions, footer aligned, top bar in one row on phones, admin create buttons hug their text, admin facts aligned, focus to the first invalid field, linked date errors, empty portfolio offers its next step). No new colors or opacities. Artifact https://claude.ai/artifact/CR19ZTcg75YPMxVFP3mYQN version 2 shows G0 next to G0b.
- 2026-11-27 G0c (agent gestion-ia, same branch, ticket 20261127-tracker-005): front-end polish with Modern Web Guidance and Astryx as checklists (control size token 36 px mouse / 44 px touch, 4 px spacing grid, one z-index scale, 175/410 ms motion tokens, scrollbar-gutter, safe centering, tabular figures, container queries on detail cards, kanban columns and admin items, nested radius, form spacing by grouping level, aria-busy loading state, 75ch line length, overflow clip). No new colors or opacities; kit wins on menus, z-index order, focus ring and uppercase labels. Artifact https://claude.ai/artifact/CR19ZTcg75YPMxVFP3mYQN version 3 shows main next to G0c; not merged.
- 2026-11-27: G0 and G0b approved by the user («Sí, fusiona todo») and merged into main. Next: G0c, a front-end polish pass using Modern Web Guidance and Astryx as guidance only.
- 2026-11-27: G0c (5350b80) approved by the user and merged into main (fast-forward). G0 is complete; not deployed yet.
- 2026-11-27: relief of gestion-ia at 36 % context (handoff Engram 791, revision 2); G1 ordered, hub ticket `20261127-tracker-006`.
- 2026-11-27 G1 (agent gestion-ia, same branch, ticket 20261127-tracker-006): deliveries. Tables deployments, deployment_checks, project_roles, project_role_members, gestion_ia_tokens (one approver per app in code; MariaDB untested). `php artisan gestion-ia:token` (trk_gia_, hash only, revoke). `POST/GET /api/v1/gestion-ia/deployments` (Panel API error shape, HTTPS only, 60/min per token, 10 failures/min per IP; idempotent by record id and SHA-256; unknown role keys become roles; rollback closes with no checks; audit «Gestión IA (<office>)»). Screens B1, B2, B4 and the «Gestión IA» section in the top bar (Admin and Gerencia; report and roles Admin only; app history hides Gestión IA entries from other roles). Contract source docs/gestion-ia-api.md. Security review: 1 medium and 4 lows fixed or documented. Verification artifact https://claude.ai/artifact/ULL9yYVgfsRcstawoamTiH ; not merged.
- 2026-11-27: G1 approved by the user and merged into main (fast-forward to d44b253); contract `despliegues-gestion-ia` 1.0.0 published in the hub. Follow-ups for G2: validate `office` against the token's app (audit label), restore the orange of the closed «Crear …» admin buttons. MariaDB still untested.
- 2026-11-27: third relief of gestion-ia at 40 % context (handoff Engram 791, revision 3); G2 ordered, hub ticket `20261127-tracker-007`.
- 2026-11-27 G2 (agent gestion-ia, same branch, ticket 20261127-tracker-007): verification from each app. Panel `/gestion-ia/panel/{app}` (A1, A2, A6) for a signed-in user or a member-only session (person of a project role without a Tracker account; row bound to the first Microsoft account; «Salir»); «Funciona» / «No funciona» (reason and screenshot through the corrections pipeline, creates a correction `correccion` / `sin_empezar`, linked and audited); final for the person, admin «Volver a pendiente» in B2; delivery closes when every check is verified. Framing only for the panel and its form answers (GESTION_IA_EMBED_ORIGINS), COOP unchanged, sign-in by popup and polling. `widget.js` (closed shadow root, iframe on GESTION_IA_SITE, own window elsewhere, postMessage checked both ways). B2: who verified, correction and screenshot links, report for `ti-seguridad`. G1 follow-ups: office label checked against the app; the closed «Crear …» summaries were already orange in main (measured, no change). Contract 1.1 in docs/gestion-ia-api.md. Security review: 1 medium and 5 lows fixed, the rest documented. Verification artifact https://claude.ai/artifact/JJNtCDrxnGZ4qYsAocKpBu ; not merged.
- 2026-11-27: G2 approved by the user and merged into main (fast-forward to 21f5b0d); contract `despliegues-gestion-ia` 1.1.0 published in the hub. Server config names: GESTION_IA_EMBED_ORIGINS, GESTION_IA_SITE. Untested: MariaDB, Safari/iOS and Firefox inside an iframe, a real phone, a real Microsoft sign-in. Not deployed.
- 2026-11-30: fourth relief of gestion-ia after G2 (handoff Engram 791, revision 4); G3 ordered, hub ticket `20261130-tracker-001`, for a new session on a new worktree.
- 2026-11-30 G3 (agent gestion-ia, new worktree, branch claude/sleepy-euclid-23b2f8, ticket 20261130-tracker-001): requests. Tables app_requests and app_request_messages (public ref `S-` + 10 random characters; MariaDB untested), nine states in one server-side transition table (RequestFlow; every allowed and forbidden triple tested). Panel A3-A5 (tab bar, «Proponer mejora» per check, «Nueva solicitud», «Mis solicitudes» with steps, thread and answer; the approver's own request starts in en_estudio) and «Por aprobar» for the area approver; B3 «Solicitudes» for Admin and Gerencia, one-tap authorization of por_autorizar by a signed-in Admin only. Bridge token (`gestion-ia:token --bridge`) and API under /api/v1/gestion-ia/bridge (list, read, question, risk, state; never leaves por_autorizar; roles, refs, states, texts and Tracker links only). `requests` field in POST /deployments (additive; the requester gets the check; Funciona → verificada, No funciona → en_desarrollo + correction). Contract 1.2 in docs/gestion-ia-api.md. Security review: 2 rounds, 1 medium and 3 lows fixed, the rest documented. Not merged.
- 2026-11-30: G3 relieved again at 43 % (handoff Engram 791, revision 5); a closing session (branch claude/loving-antonelli-838ac2) ran the final checks and published https://claude.ai/artifact/S3iqFQGdjW5JcGwuN9Kk2i . The user approved G3 and it was merged into main (fast-forward to ccd135e); contract `despliegues-gestion-ia` 1.2.0 published in the hub. No new config names; the bridge token is created on the server with `php artisan gestion-ia:token --bridge` and waits for the user's yes at deploy. Untested: MariaDB, Safari/iOS and Firefox inside an iframe, a real phone, a real Microsoft sign-in. Not deployed.
- 2026-11-30: G4 ordered (hub ticket `20261130-tracker-004`) to the gestion-ia session that closed G3 (14 % context, no relief). Docs fix e8a611b keeps README and the API doc clean for Cerebro's detector.
- 2026-11-30: hub request `20261130-centro-001` («Mis pendientes», synced with the hub's «Por hacer») accepted by the user («Sí, después de G4»); planned as G4b.
- 2026-11-30 G4 U3 (writer, branch claude/loving-antonelli-838ac2): `gestion-ia:remind` hourly (Bogotá, withoutOverlapping): reminder at 24 h to each person's own late checks (a request's check to its requester only, kind gia_reminder), escalation at 48 h to the owner (gia_escalation), `reminded_at`/`escalated_at` set in the same transaction under a lock per delivery. gia_check_failed dedupe now uses the «failed» history entry id. `mail:preview` renders every gia-* kind from in-memory data; `gestion-ia:recipients {app}` lists who would get each notice. Layout footer overridable (new-app and digest byte-identical). No API change (contract 1.2); no new cron line. Not merged.
- 2026-11-30: G4 approved by the user and merged into main (merge commit b19157c; the only conflict was this file's Progress lines); full suite on main 3149 passed. Kinds gia_delivery, gia_check_failed, gia_request, gia_reminder, gia_escalation; `gestion-ia:remind` hourly inside the existing schedule:run; contract stays 1.2. Untested: a real Graph send, MariaDB, real mail clients. G4b ordered (hub ticket `20261130-tracker-005`): owner-only «Mis pendientes», one owner account by the user's choice.
- 2026-11-30 G4b (agent gestion-ia, branch claude/loving-antonelli-838ac2, ticket 20261130-tracker-005): «Mis pendientes» for one owner account (`gestion-ia:owner {email}` / `--clear`, Admin only, everyone else 404), bridge task routes `PUT /tasks`, `GET /tasks/marks`, `POST /tasks/marks/taken` (contract 1.3), and the owner's weekly e-mail `gestion-ia:owner-digest` (Mondays 08:00 Bogotá, kind gia_owner_tasks, counts and a link only, one per ISO week). The owner is set on the server after deploy with the user's yes. Not merged.
- 2026-11-30: G4b approved by the user and merged into main (merge commit 883c960; the only conflict was this file); full suite on main 3219 passed. Contract 1.3 published in the hub. Server steps at deploy: the migration, one `gestion-ia:owner` run with the user's yes, and a web-server body limit of about 2 MB on the bridge tasks route. Untested: MariaDB, Safari and iOS, a real Graph send, the real hub bridge. Next: G5 when the user says so.
