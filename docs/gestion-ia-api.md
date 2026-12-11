# Gestión IA deliveries API, component, requests, owner's tasks, project progress and change feed (contract `despliegues-gestion-ia` 1.5)

Status: **IMPLEMENTED**. 1.0 (the deliveries API) in G1, ticket `20261127-tracker-006`; 1.1 (the verification panel and
`widget.js`, see «The component (contract 1.1)» below) in G2, ticket `20261127-tracker-007`; 1.2 (requests, the hub's
bridge and the link from a deployment to the requests it delivers, see «Requests and the bridge (contract 1.2)» below) in
G3, ticket `20261130-tracker-001`; 1.3 (the owner's manual to-dos on the bridge and the «Mis pendientes» screen, see
«The owner's tasks (contract 1.3)» below) in G4b, ticket `20261130-tracker-005`; 1.4 (every office's progress on the
bridge, see «Project progress (contract 1.4)» below) in G6a, ticket `20261202-tracker-001`; 1.5 (the hub's change feed
and the heartbeat e-mail, see «Change feed (contract 1.5)» below) in T2. Source of the contract that the
coordinator publishes in the hub after the merge. 1.1 changes nothing in the API of 1.0 except the audit actor note on
`office`. 1.2 is additive: a 1.0 or 1.1 client keeps working unchanged (a record without `requests` keeps its hash, and
the answer only gains the `requests` list). 1.3 is additive too: three new bridge routes; nothing of 1.2 changes. 1.4
is additive: one new bridge route, `PUT /projects`; nothing of 1.3 changes. 1.5 is additive: one new bridge route,
`GET /changes`, with its own limit; nothing of 1.4 changes.

### Changelog

| Version | What changed |
|---|---|
| 1.5 (2026-12-11) | Name only: the app is now called «Gestión TI» (it was «Tracker»). The API, its routes, fields, headers and the office id `tracker` are unchanged. |
| 1.5 | Bridge: `GET /changes?after=<cursor>`, counts of marks, requests, answers and checks since an opaque cursor, `ETag` / `304`, its own limit of 10 a minute. Tracker: one e-mail to the owners per outage when the hub stops calling it in working hours. |
| 1.4 | Bridge: `PUT /projects`, every office's progress (milestones, blockers, steps) in one body; archive of what the hub stops sending; `apps` mapping; `pendiente` link to the owner's tasks. |
| 1.3 | Bridge: `PUT /tasks`, `GET /tasks/marks`, `POST /tasks/marks/taken`. Tracker: «Mis pendientes» for one owner account, `php artisan gestion-ia:owner`. |
| 1.2 | Requests and improvements, the bridge token and its request routes, `requests` on a deployment record. |
| 1.1 | The verification panel and `widget.js`. |
| 1.0 | The deliveries API. |

After each deployment of an app, its office coordinator sends the deployment record to Gestión TI. The record becomes a
**delivery to verify**, with one pending check per line of «Qué probar», each for a project role. Admins see the
deliveries in «Gestión IA → Entregas» and manage the roles and their people in «Roles del proyecto». The coordinator
reads back how the checks are going with the same token.

Every value in this document is invented.

## Authentication

- One **project token** per app. Made by an admin of the server:

  ```
  php artisan gestion-ia:token APP-61 --name="Coordinador cartera"
  ```

  The token is printed **once** (`trk_gia_` + 64 base64url characters) with its id. Gestión TI stores only its SHA-256
  in `gestion_ia_tokens`. Where the coordinator keeps it is the user's decision; it never goes into a repository, ticket,
  doc or log.
- Revoke: `php artisan gestion-ia:token APP-61 --revoke=<id>`. The row stays (with `revoked_at`) for the audit trail.
  Rotation is making a new token, handing it over, then revoking the old one.
- Send it only as `Authorization: Bearer <token>`. A token in the query string or the body is ignored.
- The app is **the token's app**. No route or field names an app, so there is nothing to tamper with; another app's
  delivery answers 404.
- Missing, malformed, unknown, revoked or bridge-scoped tokens, and tokens without the `trk_gia_` prefix (a Panel token,
  for example), all answer the same `401`. The bridge token (1.2) has its own routes: see «The bridge token».
- `last_used_at` is updated at most once a minute.
- Making and revoking a token are written to the app history (name and scope only, never the hash).

## Transport and limits

- **HTTPS only.** A plain HTTP request gets `403 https_required` before the token is read: a token sent in clear must
  be treated as leaked and revoked. (`GESTION_IA_REQUIRE_HTTPS` can turn this off for local development only.)
- **60 requests a minute per token**, then `429` with `Retry-After`.
- **10 failed token checks a minute per client address**, then `429` for further failures; a valid token is never
  blocked by it. The address is right only when `TRUSTED_PROXIES` lists the real proxy.
- Send `Accept: application/json` and `Content-Type: application/json`. Times are ISO 8601; responses use UTC (`Z`).

## Routes

Base: `https://<tracker host>/api/v1/gestion-ia`

| Action | Route | Success |
|---|---|---|
| Send a deployment record (idempotent) | `POST /deployments` | `201 {data, created: true}`; same record again: `200 {data, created: false}` |
| Read a delivery | `GET /deployments/{id}` | `200 {data}` |

## The record (`POST /deployments`)

It is the deployment record of the hub (`despliegues/AAAAMMDD-HHMM-<oficina>-<sha7>.md`, design §2) as JSON. Roles only,
never people or e-mails.

| Field | Type | Rules |
|---|---|---|
| `id` | string | required; `^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$`; unique inside the app |
| `office` | string | required; `^[A-Za-z0-9][A-Za-z0-9._-]{0,39}$`; stored as sent; names the audit actor «Gestión IA (<office>)» only when it is the app code or whole words of the app name (as slugs: `cartera` for «Gestor de Cartera»), else the actor is «Gestión IA (<app name>)» (1.1) |
| `date` | string | required; ISO 8601 with offset (the deployment time), from 2020-01-01 to before 2038-01-01 |
| `version` | string | required; `^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$` (the deployed commit) |
| `previous` | string\|null | same pattern (the version a rollback returns to) |
| `prs` | int[]\|null | at most 50 numbers |
| `url` | string\|null | `http` or `https` URL, at most 255 characters |
| `result` | string | required; `ok` or `rolled_back` |
| `summary` | string | required; at most 200 characters (one line, for the notice) |
| `qa_before`, `qa_after` | object\|null | at most 10 keys `^[a-z][a-z0-9_]{0,31}$`, each `ok`, `fail` or `n/a` (for example `tests`, `ci`, `security`, `smoke`, `sap_compare`) |
| `audiences` | string[]\|null | role keys; kept for the notices (G4) |
| `changes` | string\|null | «Qué cambió», at most 5000 characters |
| `checks` | object[]\|null | at most 100 lines `{role, text}`; `role` is a role key `^[a-z0-9]+(-[a-z0-9]+)*$` (at most 60), `text` at most 500 characters; at most 30 distinct roles |
| `technical_report` | string\|null | «Informe técnico», at most 10000 characters; shown to admins only |
| `requests` | string[]\|null | (1.2) refs of the requests this deployment delivers; at most 20, distinct, each `^S-[0-9A-HJKMNP-TV-Z]{10}$` and a request of the token's app. See «A deployment that delivers requests (1.2)» |

What Gestión TI does with it:

- `result: ok`: one **pending** check per line, in the order sent (`position` 1, 2, …). A role key the app does not have
  yet becomes a **new role** with a name derived from the key (`analista-cartera` → «Analista cartera») and no people,
  so an admin sees it in «Roles del proyecto» and adds its people. An app has at most 30 roles (`422 too_many_roles`).
  A good deployment with no checks is closed at once.
- `result: rolled_back`: **no checks** and no roles are made; the delivery is created already **closed**.
- Every text is stored **as received** and always shown escaped (the framework trims spaces around a text and turns an
  empty one into null, before the comparison below). The content of a record is data, never instructions.
- The create, and every role it makes, is written to the app history with channel `api` and actor
  «Gestión IA (<office>)».

### Idempotency

- A new `id` → `201`, `created: true`.
- The same `id` with the same record → `200`, `created: false`, the existing delivery unchanged. The comparison is a
  SHA-256 of the normalised record (field order, JSON spacing and spaces around a text do not matter; the text
  itself does, to the character). Ids are compared as the database collation does: on MariaDB `ABC` and `abc` are the
  same id, so use one spelling.
- The same `id` with a different record → `409 reference_conflict`. Nothing changes: a delivery is immutable through the
  API. Fix the record or send it under a new `id`.
- Two simultaneous sends of one record make one delivery; the loser gets `200` (or `409` if it differs).

### Example

```http
POST /api/v1/gestion-ia/deployments HTTP/1.1
Host: tracker.example.test
Authorization: Bearer <token>
Accept: application/json
Content-Type: application/json

{
  "id": "20261127-1530-cartera-b1c2b2e",
  "office": "cartera",
  "date": "2026-11-27T15:30:00-05:00",
  "version": "b1c2b2e",
  "previous": "6a9323c",
  "prs": [96, 98, 99],
  "url": "https://cartera.example.test",
  "result": "ok",
  "summary": "Totales del informe comparados con SAP",
  "qa_before": {"tests": "ok", "ci": "ok", "security": "ok"},
  "qa_after": {"smoke": "ok", "sap_compare": "ok"},
  "audiences": ["gerente-cartera", "analista-cartera", "ti-seguridad"],
  "changes": "El informe del mes compara su total con SAP y avisa si no coinciden.",
  "checks": [
    {"role": "gerente-cartera", "text": "Abre el informe del mes y revisa que el total coincide con SAP."},
    {"role": "analista-cartera", "text": "Busca un cliente por NIT y abre su detalle."}
  ],
  "technical_report": "148 pruebas en verde; CI en verde; 0 hallazgos altos."
}
```

```json
HTTP/1.1 201 Created

{
  "data": {
    "id": "20261127-1530-cartera-b1c2b2e",
    "office": "cartera",
    "version": "b1c2b2e",
    "previous": "6a9323c",
    "result": "ok",
    "status": "open",
    "summary": "Totales del informe comparados con SAP",
    "deployed_at": "2026-11-27T20:30:00Z",
    "received_at": "2026-11-27T20:31:02Z",
    "closed_at": null,
    "checks_total": 2,
    "checks_verified": 0,
    "checks": [
      {"position": 1, "role": "gerente-cartera", "text": "Abre el informe del mes y revisa que el total coincide con SAP.", "status": "pending", "verified_at": null, "failure_reason": null},
      {"position": 2, "role": "analista-cartera", "text": "Busca un cliente por NIT y abre su detalle.", "status": "pending", "verified_at": null, "failure_reason": null}
    ],
    "requests": []
  },
  "created": true
}
```

(`requests` is in every answer since 1.2; it is empty when the record cites none.)

## Reading a delivery (`GET /deployments/{id}`)

Same `data` shape as above. It is how the coordinator learns about failures: each check has `status` (`pending`,
`passed`, `failed`), `verified_at` and `failure_reason`. It **never** returns names, e-mails or images: people and
screenshots stay in Gestión TI. The delivery closes (`status: closed`, `closed_at`) when every check is verified from the
panel (1.1). A check an admin puts back to pending reopens its delivery. Since 1.2, `requests` lists the requests this
delivery delivered, each `{ref, status}` with its state now (`desplegada`, then `verificada` or back to `en_desarrollo`).

## Errors

JSON, one shape (the Panel API's): `{"error": {"code": "…", "message": "…", "fields": {"field": ["…"]}}}` (`fields`
only on `422 validation_failed`).

| HTTP | `code` | When |
|---|---|---|
| 401 | `unauthenticated` | missing, malformed, unknown, revoked or wrong-scope token (same answer for all) |
| 403 | `https_required` | the request did not arrive over HTTPS |
| 404 | `not_found` | no delivery with that id in the token's app; (1.2) no request with that ref, or a malformed ref; an unknown route |
| 405 | `method_not_allowed` | wrong method on a known route |
| 409 | `reference_conflict` | the `id` exists with a different record |
| 409 | `transition_not_allowed` | (1.2, bridge) the request's state does not allow that move for the bridge; nothing changes |
| 409 | `conflict` | (1.3, task writes; 1.4, `PUT /projects`) another change to the same rows won a race that persisted after the retries (deadlock, lock wait timeout, the same new task created twice); nothing changed, send the same body again |
| 413 | `payload_too_large` | (1.3) the `PUT /tasks` body, or (1.4) the `PUT /projects` body, is over 1 MiB (1,048,576 bytes); refused before validation, nothing is written |
| 422 | `validation_failed` | a field is missing, too long or malformed (see `fields`); (1.2) a cited request ref that is not a request of the token's app (`fields.requests`: «Unknown request ref: …»); a bridge query or body out of its rules; (1.3) a task body out of its limits, or an id twice in one body (nothing is written); (1.4) a project body out of its limits, an office twice in one body, a milestone id twice in one office, `blocked_by` missing on a `blocked` milestone or sent on another, or `progress` 100 on a milestone that is not `done` (nothing is written) |
| 422 | `too_many_roles` | the record would take the app over 30 roles |
| 429 | `too_many_requests` | rate limit or failed-token limit (`Retry-After`) |
| 500 | `server_error` | unexpected; nothing partial is left (one transaction). (1.3) A database error in a task write, or (1.4) in `PUT /projects`, answers this shape and is logged by its exception class only, never with the hub's texts or ids |

## The component (contract 1.1)

The people of each project role verify their checks from inside their own app. The app includes one script; Gestión TI
does the rest.

### Embedding

```html
<script src="https://tracker.example.test/gestion-ia/widget.js" data-proyecto="APP-61" defer></script>
```

- `data-proyecto` is the app's code in Gestión TI (`^[A-Za-z0-9][A-Za-z0-9-]{0,31}$`). Without a valid code the script
  does nothing.
- The script adds **one** element at the end of `<body>` (`<div data-gestion-ia-widget>`) and keeps everything else in a
  closed shadow root: no global variable, no `style` attribute, no CSS that reaches the host page. Including it twice
  adds it once. If its stylesheet cannot load, the launcher stays hidden and the page is untouched.
- It adds the button **«Pruebas y solicitudes»** at the bottom right (the page's orange while the panel is closed). Esc
  closes the panel and the focus goes back to the button. On a phone (under 640 px) the panel fills the screen.
- The host page's `<html data-theme="light|dark">`, when present, is followed; otherwise the system scheme.

### Same site and another site

| Host | What the button does |
|---|---|
| Same site as Gestión TI: a host of `GESTION_IA_SITE` (for example `cartera.example.test` when the site is `example.test`), over https | Opens the panel in an iframe inside a floating glass container (screens A1, A2). Gestión TI's session cookie (`SameSite=Lax`) is sent because the frame is same-site. The button shows the person's pending checks as a count. **The host origin must also be in `GESTION_IA_EMBED_ORIGINS`**, or the browser refuses to frame the panel. |
| Any other site | Opens the panel in a small top-level window (A6, `noopener`). No count: the launcher has no session there. |

Signing in: Microsoft refuses to be framed. Inside the iframe, «Iniciar sesión» opens the Gestión TI sign-in in a top-level
popup; the panel checks every 2 seconds (up to 5 minutes) whether the session exists and then reloads itself. The popup
never talks to the page: Gestión TI keeps `Cross-Origin-Opener-Policy: same-origin`, which cuts the popup off from the
host page, so nothing depends on `window.opener`. In the separate window (A6) the sign-in happens in that window.

Who gets in: a person listed in a role of the app («Roles del proyecto»), matched by the e-mail of their Microsoft account
(case-insensitive), sees only the checks of their roles. The first Microsoft account (tenant and object id) that uses a
person's row is bound to it: another account whose e-mail claim says the same address is not that person. Without a
Gestión TI account they get a member-only session that opens the panel and nothing else, for at most 12 hours, and that
«Salir de esta cuenta» ends. A real Gestión TI sign-in in the same browser replaces it. Admins see every check of the app (1.2: except the check of someone else's request).

### What the panel does

- Lists the open deliveries of the app (after a good deployment) that have checks for the person, newest first.
- «Funciona» marks a check passed. «No funciona» needs a reason (up to 1000 characters) and a screenshot (pasted with
  Ctrl+V, dropped, or attached from the phone; PNG, JPEG or WebP up to 5 MB, the corrections' rules). It creates a
  correction in the app (kind `correccion`, stage `sin_empezar`, «No funciona: <check>» and the reason, with the
  screenshot) and links it to the check.
- A verification is final. Only an admin puts a check back to pending, from the delivery's screen in Gestión TI.
- The delivery closes when every check is verified (passed or failed). `GET /deployments/{id}` shows it.
- Every verification, failure, closing and reset is written to the app history.

### The host's Content-Security-Policy

A host with a CSP must allow Gestión TI's origin in:

| Directive | Why |
|---|---|
| `script-src` | `widget.js` |
| `style-src` | `widget.css`, loaded inside the widget's shadow root |
| `frame-src` (or `child-src`) | the panel iframe, same-site hosts only |

Nothing else: the widget uses no inline script or style, no `eval`, and opens the A6 window with `window.open`.

### Messages between the host and the panel

Both sides check the **origin and the window** of every message and its **exact shape** (these keys and no others); a
message that does not match is ignored. Message data is never used as HTML. The panel learns the host origin from the
iframe address (`?origen=`) and uses it only when it is in `GESTION_IA_EMBED_ORIGINS`.

| From → to | Data | Target origin |
|---|---|---|
| panel → host | `{"source": "gestion-ia", "version": 1, "type": "count", "pending": <integer 0-999>}` | the host origin |
| panel → host | `{"source": "gestion-ia", "version": 1, "type": "close"}` (its close button or Esc) | the host origin |
| host → panel | `{"source": "gestion-ia-host", "version": 1, "type": "open"}` (the panel opened: it takes the focus) | the Gestión TI origin |

The host accepts panel messages only from the Gestión TI origin and from its own iframe; the panel accepts host messages only
from the configured host origin and from its parent window.

### Server settings (names only, set by the server admin)

| Name | What |
|---|---|
| `GESTION_IA_EMBED_ORIGINS` | Comma-separated host origins that may frame the panel (`https://cartera.example.test,https://otra.example.test`). Only plain `https://host[:port]` origins are kept (`http://localhost` only outside production). Sent as `frame-ancestors` on the panel page and the answers of its forms; every other page stays `X-Frame-Options: DENY`. Keep the list to the apps that embed the panel: a listed origin can frame its buttons. Empty: the panel cannot be framed anywhere. |
| `GESTION_IA_SITE` | The registrable domain Gestión TI shares with its hosts (`example.test`). Empty: the button always opens the separate window. |
| `APP_URL` | The Gestión TI origin written into `widget.js` (already set on every server). |

`widget.js` and `widget.css` are public, sent without a session or cookie, and cached 5 minutes.

### Known limits in 1.1

- A listed host page (or a flaw in one) could overlay the framed panel and trick a person into pressing «Funciona». The
  list of embed origins is the control; an admin can put a wrong verification back to pending.
- An admin who rejects an identity request does not stop a listed person from the panel: remove them from the role.
- The binding to a Microsoft account is trust on first use: until a person first signs in, an account of an allow-listed
  tenant whose e-mail claim says that person's address could take their place. The binding is not shown on the roles
  screen yet; to undo a wrong one, remove the person from the role and add them again.
- The panel shows the app's name before sign-in to anyone who knows its code.
- On a same-site host the browser sends the Gestión TI session cookie with `widget.js`, so those requests are not cached.

### Untested in 1.1

- Safari and iOS inside an iframe (Intelligent Tracking Prevention with a same-site frame), Firefox, a real phone.
- A real Microsoft sign-in through the popup, and whether every browser lets the end page close itself (it says to close
  it otherwise).
- MariaDB 10.11 (the new migration ran on SQLite only).

## Requests and the bridge (contract 1.2)

A person of a project role files a **request** («solicitud») for their app, or an **improvement** («mejora») about one
of their checks, from the panel. The app's area approver approves it; the office coordinator studies it through the
hub's **bridge**; a high-risk one waits for the owner's one-tap authorization in Gestión TI; the deployment that ships
it cites it, and the requester verifies it with «Funciona» or «No funciona».

### Quick path for the coordinator

1. `GET /bridge/requests` lists the requests waiting for study (`en_estudio`).
2. Ask (`POST …/questions`), classify the risk (`POST …/risk`), or reject (`POST …/state`).
3. Low risk (or authorized) goes to `en_desarrollo`; build and deploy it.
4. Cite its ref in the deployment record (`"requests": ["S-…"]`); the requester gets a check for it.

### The bridge token

- One token for the hub's bridge, belonging to no app. Made by an admin of the server:

  ```
  php artisan gestion-ia:token --bridge --name="Puente del hub"
  ```

  Same rules as a project token: printed **once** (`trk_gia_` + 64 base64url characters) with its id, only its SHA-256
  stored, never written to a repository, ticket, doc or log. Making and revoking it are written to the history (name and
  scope only).
- **At most one active bridge token.** A second one is refused until the first is revoked:
  `php artisan gestion-ia:token --bridge --revoke=<id>`. Rotation is revoke, then make a new one. An app code together
  with `--bridge` is refused.
- Same transport and limits as the deliveries API: `Authorization: Bearer` only, HTTPS only (`403 https_required` before
  the token is read), 60 requests a minute per token, 10 failed token checks a minute per client address. `GET /changes`
  (1.5) has its own 10 a minute instead, apart from these 60.
- **Scopes do not cross.** A project token on a bridge route and the bridge token on a deliveries route both get the same
  `401 unauthenticated` as an unknown token.
- The bridge token reads **every app's** requests, but only those the area approver approved: a request waiting for
  approval, or turned down by the approver, answers `404` on every bridge route. It never authorizes and never takes a
  request out of `por_autorizar`.
- Every change it makes is written to the app history with channel `api` and actor «Gestión IA (puente)».

### Bridge routes

Base: `https://<tracker host>/api/v1/gestion-ia/bridge`. `{ref}` is a request's public reference
(`^S-[0-9A-HJKMNP-TV-Z]{10}$`, Crockford base32); an unknown or malformed ref is a `404 not_found`.

| Action | Route | Body | Success |
|---|---|---|---|
| List requests | `GET /requests` | query `?app=<code>` (optional, at most 32 characters, case-insensitive), `?status=<state>` (optional, any state but `nueva` and `por_aprobar`; default `en_estudio`) | `200 {data: [request]}`, at most 100, least recently updated first; an unknown app gives `[]` |
| Read one | `GET /requests/{ref}` | | `200 {data: request}` |
| Ask a question | `POST /requests/{ref}/questions` | `{"body": "…"}` required, at most 2000 characters | `200 {data}`, state `con_preguntas` |
| Classify the risk | `POST /requests/{ref}/risk` | `{"risk": "alto"\|"bajo", "class": "<class of that risk>"}`, both required | `200 {data}`: `alto` → `por_autorizar`, `bajo` → `en_desarrollo` |
| Move the state | `POST /requests/{ref}/state` | `{"status": "en_desarrollo"\|"rechazada", "reason": "…"}`; `reason` required for `rechazada`, at most 500 characters | `200 {data}` |

Every write answers the request as it is after the change. A refused move is `409 transition_not_allowed` and changes
nothing (a refused question leaves no message behind).

### The request (`data`)

| Field | Type | What |
|---|---|---|
| `ref` | string | public reference, `S-` + 10 characters |
| `app` | string | the app's code (`APP-61`) |
| `kind` | string | `solicitud` (a new need) or `mejora` (about a check) |
| `status` | string | one of the nine states below |
| `risk` | string\|null | `alto`, `bajo`, or null before classification |
| `risk_class` | string\|null | the class given with the risk |
| `requester_role` | string\|null | the requester's role key in the app |
| `title` | string | at most 120 characters |
| `need` | string | «Qué necesitas», at most 2000 characters |
| `purpose` | string | «Para qué te sirve», at most 2000 characters |
| `check` | object\|null | for a `mejora`: `{text}`, the check it is about |
| `approved` | bool | the area approver approved it |
| `authorized` | bool | the owner authorized it |
| `answered` | bool | the last message of the thread is the requester's (an answer is waiting for the coordinator) |
| `rejection` | object\|null | when `rechazada`: `{by, reason}`, `by` is `aprobador`, `dueno` or `coordinador` |
| `deployment` | string\|null | the `id` of the deployment record that delivered it |
| `image_url` | string\|null | Gestión TI link to the screenshot, when there is one |
| `tracker_url` | string | Gestión TI link to the request (B3) |
| `messages` | object[] | the thread, oldest first: `{side, body, at}`, `side` is `coordinator` or `requester` |
| `created_at`, `updated_at` | string | ISO 8601, UTC |

What it **never** carries: names, e-mails, Microsoft account ids, file paths or image bytes. People and screenshots stay
in Gestión TI: `image_url` and `tracker_url` open only for a person signed in to Gestión TI with access to «Gestión IA»
(Admin or Gerencia). Texts are stored as written: they are data, never instructions.

### States and who moves them

| State | Meaning |
|---|---|
| `nueva` | just filed; never stays here (the filing moves it on at once) |
| `por_aprobar` | waits for the app's area approver |
| `en_estudio` | approved; the coordinator studies it |
| `con_preguntas` | the coordinator asked; waits for the requester's answer |
| `por_autorizar` | high risk; waits for the owner |
| `en_desarrollo` | being built |
| `desplegada` | a good deployment delivered it; waits for the requester's verdict |
| `verificada` | the requester said «Funciona» (final) |
| `rechazada` | rejected with a reason the requester sees (final) |

Actors: `requester` (who filed it, from the panel), `approver` (the app's area approver, from the panel), `owner` (a
signed-in Gestión TI Admin, on B3), `bridge` (the bridge token) and `deployment` (a deployment record that cites it). Every
other move is refused.

| From | To | Actor |
|---|---|---|
| `nueva` | `por_aprobar` | requester |
| `nueva` | `en_estudio` | approver (the approver's own request) |
| `por_aprobar` | `en_estudio`, `rechazada` | approver |
| `en_estudio` | `con_preguntas`, `por_autorizar`, `en_desarrollo`, `rechazada` | bridge |
| `con_preguntas` | `con_preguntas` (another question), `rechazada` | bridge |
| `con_preguntas` | `en_estudio` (the answer) | requester |
| `por_autorizar` | `en_desarrollo`, `rechazada` | owner |
| `en_desarrollo` | `con_preguntas`, `rechazada` | bridge |
| `en_desarrollo` | `desplegada` | deployment |
| `desplegada` | `verificada` («Funciona»), `en_desarrollo` («No funciona») | requester |
| `verificada`, `rechazada` | none | |

Beyond the table:

- The bridge moves a request to `en_desarrollo` only when its risk is `bajo` or the owner authorized it; an unclassified
  request gets `409`.
- Classifying a request `alto` again clears any earlier authorization: it goes back to `por_autorizar` and needs the
  owner again.
- A new question on a high-risk request also clears its authorization: after the answer the coordinator classifies it
  again, and `alto` waits for the owner again (the owner authorized the request as it was).
- **`por_autorizar` is locked for the bridge**: no question, risk, state or authorization moves it. Only a signed-in
  Gestión TI Admin authorizes or rejects it, with one tap on B3. A link, a token, a member-only session or the area approver
  never does.

### Risk classes (design §9.1)

The coordinator classifies; when in doubt, the risk is `alto`. `class` must be one of its risk's classes (`422`
otherwise).

| Risk | Class | Meaning |
|---|---|---|
| `alto` | `permisos` | permissions, roles or sign-in |
| `alto` | `seguridad` | anything about security |
| `alto` | `datos_en_bloque` | deleting or bulk-changing data |
| `alto` | `dinero` | money |
| `alto` | `integraciones` | a new integration or external service |
| `alto` | `secretos` | secrets or environment values |
| `alto` | `otra_app` | a change that affects another app or a contract |
| `alto` | `datos_personales` | exposing personal data |
| `bajo` | `pantallas` | screens and their layout |
| `bajo` | `informes` | reports |
| `bajo` | `campos_lectura` | read-only fields |
| `bajo` | `errores` | fixing a bug |

### Examples (bridge)

```http
GET /api/v1/gestion-ia/bridge/requests?app=APP-61 HTTP/1.1
Host: tracker.example.test
Authorization: Bearer <token>
Accept: application/json
```

```json
HTTP/1.1 200 OK

{
  "data": [
    {
      "ref": "S-7K2M9QX4TB",
      "app": "APP-61",
      "kind": "solicitud",
      "status": "en_estudio",
      "risk": null,
      "risk_class": null,
      "requester_role": "analista-cartera",
      "title": "Filtrar la cartera por asesor",
      "need": "Ver solo los clientes de un asesor en el informe.",
      "purpose": "Preparar la reunión semanal de cada asesor.",
      "check": null,
      "approved": true,
      "authorized": false,
      "answered": true,
      "rejection": null,
      "deployment": null,
      "image_url": null,
      "tracker_url": "https://tracker.example.test/gestion-ia/solicitudes/14",
      "messages": [
        {"side": "coordinator", "body": "¿Incluye los asesores inactivos?", "at": "2026-11-30T14:02:10Z"},
        {"side": "requester", "body": "Solo los activos.", "at": "2026-11-30T15:20:44Z"}
      ],
      "created_at": "2026-11-30T13:40:00Z",
      "updated_at": "2026-11-30T15:20:44Z"
    }
  ]
}
```

A question, a high-risk classification and a rejection (each answers `200 {data}` with the request after the change):

```http
POST /api/v1/gestion-ia/bridge/requests/S-7K2M9QX4TB/questions HTTP/1.1
Content-Type: application/json

{"body": "¿El filtro debe guardarse para la próxima vez?"}
```

```http
POST /api/v1/gestion-ia/bridge/requests/S-3HD8W1RZ6N/risk HTTP/1.1
Content-Type: application/json

{"risk": "alto", "class": "datos_personales"}
```

→ `data.status` is `por_autorizar`, `data.authorized` is `false`.

```http
POST /api/v1/gestion-ia/bridge/requests/S-9PV4C2KE0M/state HTTP/1.1
Content-Type: application/json

{"status": "rechazada", "reason": "Ya existe en el informe del mes."}
```

→ `data.status` is `rechazada`, `data.rejection` is `{"by": "coordinador", "reason": "Ya existe en el informe del mes."}`.

The same move on a request in `por_autorizar`:

```json
HTTP/1.1 409 Conflict

{"error": {"code": "transition_not_allowed", "message": "A request in por_autorizar cannot move to rechazada."}}
```

### A deployment that delivers requests (1.2)

`POST /deployments` takes the optional field `requests`, a list of request refs:

- **Additive.** A 1.0 record (without `requests`, or with an empty list) keeps exactly its normalised array and its hash,
  so its replay is still `200, created: false`. A record that cites requests includes them in its hash: the same record
  again replays, the same `id` with other refs is `409 reference_conflict`.
- **Of the token's app only.** A ref that is not a request of the token's app (unknown, or of another app: the same
  answer) refuses the whole record with `422 validation_failed`, `fields.requests: ["Unknown request ref: S-…"]`, and
  nothing is made. This is checked for a `rolled_back` record too.
- **`result: ok`**: each cited request in `en_desarrollo` becomes `desplegada`, is linked to the delivery, and gets one
  pending check **for its requester only** («Prueba tu solicitud: «<title>». ¿Quedó como la pediste?», or «Prueba tu
  mejora: …»), after the record's own checks. Its `role` is the requester's role key. Other members of that role do not
  see it. Cited requests in any other state are left as they are.
- **`result: rolled_back`** delivers no request.
- A delivery whose only checks are request checks stays **open** until they are verified.
- **«Funciona»** on a request check makes the request `verificada`. **«No funciona»** sends it back to `en_desarrollo`
  and makes the correction, as for any check (1.1).
- The answer (and `GET /deployments/{id}`) carries `requests: [{ref, status}]`.

```http
POST /api/v1/gestion-ia/deployments HTTP/1.1
Host: tracker.example.test
Authorization: Bearer <token>
Accept: application/json
Content-Type: application/json

{
  "id": "20261202-1010-cartera-4f7a0d1",
  "office": "cartera",
  "date": "2026-12-02T10:10:00-05:00",
  "version": "4f7a0d1",
  "previous": "b1c2b2e",
  "result": "ok",
  "summary": "Filtro por asesor en el informe de cartera",
  "checks": [
    {"role": "gerente-cartera", "text": "Abre el informe del mes y revisa que el total no cambió."}
  ],
  "requests": ["S-7K2M9QX4TB"]
}
```

```json
HTTP/1.1 201 Created

{
  "data": {
    "id": "20261202-1010-cartera-4f7a0d1",
    "office": "cartera",
    "version": "4f7a0d1",
    "previous": "b1c2b2e",
    "result": "ok",
    "status": "open",
    "summary": "Filtro por asesor en el informe de cartera",
    "deployed_at": "2026-12-02T15:10:00Z",
    "received_at": "2026-12-02T15:11:20Z",
    "closed_at": null,
    "checks_total": 2,
    "checks_verified": 0,
    "checks": [
      {"position": 1, "role": "gerente-cartera", "text": "Abre el informe del mes y revisa que el total no cambió.", "status": "pending", "verified_at": null, "failure_reason": null},
      {"position": 2, "role": "analista-cartera", "text": "Prueba tu solicitud: «Filtrar la cartera por asesor». ¿Quedó como la pediste?", "status": "pending", "verified_at": null, "failure_reason": null}
    ],
    "requests": [{"ref": "S-7K2M9QX4TB", "status": "desplegada"}]
  },
  "created": true
}
```

### The panel side

The panel of contract 1.1 gains a tab bar. Same entry rules: a signed-in Gestión TI user or a member-only session of a
person in a role of the app; nobody else (sign-in screen, or `403`). A member-only session still opens only the panel.

| Screen | Who | What |
|---|---|---|
| «Mis solicitudes» (A5) | any person of the app | their **own** requests of this app (same Microsoft account), newest first, at most 30; the detail shows the state, the thread, the rejection reason, and the answer form while `con_preguntas` (at most 2000 characters; back to `en_estudio`) |
| «Nueva solicitud para esta app» (A4) | any person of the app | title (at most 120), what they need and what for (at most 2000 each), optional screenshot (PNG, JPEG or WebP up to 5 MB, the corrections' rules); starts in `por_aprobar` |
| «Proponer mejora» (A3), one per check | any person who can see that check | the same form, linked to the check; the request is a `mejora` |
| «Por aprobar» | only the app's area approver | the app's requests in `por_aprobar`: «Aprobar» (→ `en_estudio`) or «Rechazar» with a reason (at most 500) |

- The area approver's **own** request starts approved, in `en_estudio`.
- A request of another person or app is a `404`, not told apart from one that does not exist.
- Filing is limited to **5 a minute and 30 an hour per person**; answers, approvals and rejections use the panel's limit.
- Framed routes (`frame-ancestors` from `GESTION_IA_EMBED_ORIGINS`): `/gestion-ia/panel/{app}/solicitudes`,
  `…/solicitudes/nueva`, `…/solicitudes/{ref}` and its answer, `…/aprobar` and its actions. The screenshot route
  `…/solicitudes/{ref}/captura` is **never** framed; it opens for the requester, the app's area approver and admins.

### B3 «Solicitudes» in Gestión TI

`/gestion-ia/solicitudes`, in the «Gestión IA» section: every request of every app, filters by state and app, and the
detail (thread, risk, history, screenshot).

- **Admin and Gerencia** see it. **Gerencia reads only.**
- **Only a signed-in Admin** (the owner) authorizes or rejects (with a reason) a request in `por_autorizar`, with one
  tap; the Microsoft account they signed in with is shown next to «Autorizar».
- The area approver acts from the panel's «Por aprobar», not here.

### Known limits in 1.2

- No e-mail notices yet (G4): approvers and the owner see their queues only on screen («Por aprobar», B3).
- Putting a request's check back to pending from B2 leaves the request's state as it is (`verificada` or
  `en_desarrollo`).
- The bridge token reads every app's approved requests: it is one token for the whole hub.
- The risk class is the coordinator's word: a request classified `bajo` goes to development without the owner, and the
  Gestión TI cannot check that judgement.
- A listed embed origin (or a flaw in one) could overlay the framed «Por aprobar» and trick the approver into pressing
  «Aprobar», which has no confirmation step. The list of embed origins is the control, as in 1.1.
- Deleting an app removes its requests but not their screenshot files on the private disk.
- The area approver opens a request's screenshot only while it waits for approval; an admin sees every check of the
  panel except the check of someone else's request (that verdict is the requester's alone).
- Two `gestion-ia:token --bridge` runs at the same moment could each make a token; revoke the extra one.
- A delivery that delivered a request stays open until its requester verifies it: an admin cannot give that verdict and
  there is no «close delivery» action yet.
- A low-risk request that gets a question is not forced to be classified again after the answer; that judgement is the
  coordinator's.
- A project token that cites the ref of one of its app's requests not yet in development gets `201`, while an unknown
  ref gets `422`: it learns that the ref exists in its own app (refs are random, 50 bits).

### Untested in 1.2

- MariaDB 10.11 (the `app_requests` migration ran on SQLite only).
- Safari and iOS inside an iframe, for the new framed pages.
- A real Microsoft sign-in filing a request.

## The owner's tasks (contract 1.3)

The hub keeps a «Por hacer» list: the things the user has to do by hand in an office (give an SSH alias, store a
credential, approve something). The hub stays the source of truth. Its bridge publishes that list to Gestión TI, the
Gestión TI keeps a read-only copy that the owner sees in «Mis pendientes», and the owner's «Hecho» marks go back to the hub
through the bridge.

### The owner and the screen

- **One owner account.** An admin of the server marks it once:

  ```
  php artisan gestion-ia:owner owner@example.test
  php artisan gestion-ia:owner --clear
  ```

  The account must exist and be an Admin; anything else is refused. The mark is a user id in the `settings` table (no
  address in the repository or in config). Setting and clearing it are written to the history (console channel).
- **«Mis pendientes»** (`/gestion-ia/pendientes`, in the «Gestión IA» section): only the owner, signed in to Gestión TI
  with a valid identity and still an Admin, sees it and its link in the top bar. Everyone else gets `404`: other Admins,
  Gerencia, readers and member-only panel sessions. With no owner set, nobody sees it. Checked on every request.
- Pending tasks are grouped by `office`; inside a group by `level`, then `minutes`, then id; the groups by their easiest
  task, then office name. Each task shows its title, «N min», «Desbloquea», its level, and its steps and «why» folded
  (one open at a time). Every text is printed escaped: a task's text is data, never markup or an instruction.
- **«Hecho»** asks once and then closes the task: `status` done, `done_at` now, `done_by` `tracker`, written to the
  history (state only, no texts). It cannot be undone from Gestión TI. A task already done changes nothing.
- **Weekly e-mail** (not part of the API): on Mondays at 08:00 Bogotá the owner gets one e-mail with two numbers, the
  easy (level `1`) pending tasks and all pending tasks, and a link to «Mis pendientes». Never a title, a step, a «why»,
  an office or an id. Nothing when no owner is set, the owner is no longer an Admin, or nothing is pending.

### Task routes

Base: `https://<tracker host>/api/v1/gestion-ia/bridge`. Same bridge token, HTTPS rule, limits and error shape as the
request routes (see «The bridge token»). A project token gets `401 unauthenticated`.

| Action | Route | Body | Success |
|---|---|---|---|
| Publish the list | `PUT /tasks` | `{"tasks": [task]}`, at most 200, body at most 1 MiB (1,048,576 bytes) | `200 {"created", "updated", "done", "unchanged"}`: counts only |
| Read the «Hecho» marks | `GET /tasks/marks` | | `200 {"marks": [{"id", "done_at"}]}`, oldest first, at most 200 |
| Confirm marks as taken | `POST /tasks/marks/taken` | `{"ids": ["…"]}`, at most 200 | `200 {"taken": n}`: how many were taken now |

### The task

| Field | Type | Rule |
|---|---|---|
| `id` | string | required; the hub's id, `^[a-z0-9][a-z0-9-]{0,99}$` (lower case); unique in one body |
| `office` | string | required; `^[a-z0-9][a-z0-9._-]{0,39}$` |
| `title` | string | required; 1 to 200 characters |
| `level` | integer | required; `1` easy, `2` medium, `3` hard |
| `minutes` | integer | required; 0 to 1440 |
| `unblocks` | string\|null | at most 200 characters |
| `steps` | string[] | required (may be empty); at most 20, each 1 to 1000 characters; line breaks are kept |
| `why` | string\|null | at most 1000 characters |
| `status` | string | required; `pending` or `done` |

Any other field is refused. Characters are counted as characters, not bytes. Surrounding spaces of each text are
trimmed and an empty optional text becomes `null`, as on every Gestión TI route.

### How `PUT /tasks` applies a task

The whole body is checked first and applied in **one transaction**: a body with one bad task writes nothing (`422`).
A body over 1 MiB (1,048,576 bytes, by its `Content-Length` or, without it, by the bytes received) is refused with
`413 payload_too_large` before it is validated; nothing is written. Split a larger list over several calls.

| Gestión TI has | The hub sends | Result | Counted as |
|---|---|---|---|
| no task with that id | `pending` | created, pending | `created` |
| no task with that id | `done` | created, done by the hub (`done_by` `hub`, `done_at` now) | `created` |
| a pending task | `pending`, some field different | its fields replaced by the sent ones | `updated` |
| a pending task | `pending`, every field equal | nothing written (`updated_at` stays) | `unchanged` |
| a pending task | `done` | done by the hub, `done_at` now; texts kept | `done` |
| a done task (hub or Gestión TI) | anything | nothing written: it stays done as it is | `unchanged` |

- **Idempotent:** the same body twice answers all `unchanged` the second time and writes nothing.
- **A task the hub stops sending is not deleted.** It stays as it is, pending or done, until the hub sends it as `done`.
  To take a task off the owner's screen, send it once with `"status": "done"`.
- A task the owner marked «Hecho» stays done even if the hub still sends it as pending: the hub reads the mark from
  `GET /tasks/marks` and closes its own copy.
- Existing rows are locked while the body is applied, so a «Hecho» tapped at the same moment is applied after it and
  never lost.
- A deadlock or lock wait timeout is retried up to 3 times; a race that persists is `409 conflict`, any other database
  error `500 server_error`. Either way nothing changed and the same body can be sent again. The server log gets the
  exception class only, never a title, a step, a «why» or an id. `POST /tasks/marks/taken` follows the same rules.
- The history gets one entry per call that changed something, with the four counts only (no ids, no texts), channel
  `api`, actor «Gestión IA (puente)». A call that changes nothing writes no entry.

### The «Hecho» flow

1. The owner taps «Hecho» in «Mis pendientes»: the task is done by Gestión TI.
2. `GET /tasks/marks` lists it (`done_by` `tracker`, not taken yet) with its `done_at`, in UTC.
3. The hub closes its own copy, then confirms with `POST /tasks/marks/taken`. The mark leaves the list.

Confirming twice is harmless (`taken: 0` the second time). Unknown ids, pending tasks and tasks the hub closed are
ignored. Each `ids` entry follows the `id` rule above. A confirmation that took at least one mark is written to the
history with its count only.

### Examples (tasks)

```http
PUT /api/v1/gestion-ia/bridge/tasks HTTP/1.1
Host: tracker.example.test
Authorization: Bearer <token>
Accept: application/json
Content-Type: application/json

{
  "tasks": [
    {
      "id": "ejemplo-alias",
      "office": "ejemplo",
      "title": "Dar el alias SSH del servidor de pruebas",
      "level": 1,
      "minutes": 5,
      "unblocks": "El primer despliegue de prueba",
      "steps": ["Abrir una terminal", "Copiar el alias de ejemplo en el chat"],
      "why": "Sin el alias no hay despliegue de prueba.",
      "status": "pending"
    },
    {
      "id": "ejemplo-informe",
      "office": "otra-oficina",
      "title": "Revisar el informe de ejemplo",
      "level": 2,
      "minutes": 15,
      "unblocks": null,
      "steps": [],
      "why": null,
      "status": "done"
    }
  ]
}
```

```json
HTTP/1.1 200 OK

{"created": 1, "updated": 0, "done": 1, "unchanged": 0}
```

```http
GET /api/v1/gestion-ia/bridge/tasks/marks HTTP/1.1
Host: tracker.example.test
Authorization: Bearer <token>
Accept: application/json
```

```json
HTTP/1.1 200 OK

{"marks": [{"id": "ejemplo-alias", "done_at": "2026-12-01T14:05:00Z"}]}
```

```http
POST /api/v1/gestion-ia/bridge/tasks/marks/taken HTTP/1.1
Host: tracker.example.test
Authorization: Bearer <token>
Accept: application/json
Content-Type: application/json

{"ids": ["ejemplo-alias"]}
```

```json
HTTP/1.1 200 OK

{"taken": 1}
```

A body out of its limits:

```json
HTTP/1.1 422 Unprocessable Content

{"error": {"code": "validation_failed", "message": "The request is not valid.", "fields": {"tasks.0.level": ["The selected tasks.0.level is invalid."]}}}
```

### What the task routes never answer

Only counts, the hub's own ids and the times of the owner's marks. Never a title, a step, an office, a «why», an account
or anything else the hub did not send.

### Known limits in 1.3

- The bridge token publishes and closes every task: it is the hub's one channel, as in 1.2.
- A task stays in Gestión TI forever once published (no delete route); closed tasks are kept for the history.
- A body is at most 1 MiB, so 200 tasks at every field limit (20 steps of 1000 characters each) do not fit in one call.
  Send pending tasks and recent closes only, and split a larger list over several calls (each one is its own upsert).
- The 1 MiB check runs after the framework has read the JSON body (its global input middleware), so it stops the
  validation and the writes, not the read. The web server's own body limit for `/api/v1/gestion-ia/bridge/tasks`
  (for example 2 MB) is what refuses a huge body before PHP reads it.
- `GET /tasks/marks` carries the 200 oldest marks; confirm them and read again for more.

### Untested in 1.3

- MariaDB 10.11 (the `gestion_ia_tasks` migration and the row locks ran on SQLite only).
- Two publishes of the same new task at the same instant (one retry on a unique-key hit, not exercised).

## Project progress (contract 1.4)

The hub keeps one progress file per office: its milestones, how far each one is, why a milestone is blocked, who blocks
it and since when, and the steps to finish it. Its bridge publishes every office in one call. Gestión TI keeps a
read-only copy for the progress board (the board's screens come later, in G6b) and joins it with each app's kanban and
the owner's pending tasks (contract 1.3). The hub stays the source of truth.

### Project route

Base: `https://<tracker host>/api/v1/gestion-ia/bridge`. Same bridge token, HTTPS rule, rate limits and error shape as
the request and task routes (see «The bridge token»). A project token gets `401 unauthenticated`.

| Action | Route | Body | Success |
|---|---|---|---|
| Publish every office's progress | `PUT /projects` | `{"offices": [office]}`, the whole board, body at most 1 MiB (1,048,576 bytes) | `200 {"offices": counts, "milestones": counts, "unknown_apps": [code]}` |

`counts` is `{"created", "updated", "unchanged", "archived", "restored"}`. `unknown_apps` lists the codes of the body
that match no app of Gestión TI (see «The `apps` mapping»).

### The office

| Field | Type | Rule |
|---|---|---|
| `office` | string | required; the hub's office id, `^[a-z0-9][a-z0-9._-]{0,39}$` (as in 1.3); unique in one body |
| `name` | string | required; 1 to 80 characters; the name the board shows |
| `apps` | string[] | required (may be empty); at most 10 Gestión TI app codes, each `^[A-Za-z0-9][A-Za-z0-9-]{0,19}$` (for example `APP-17`) |
| `summary` | string | required; 1 to 300 characters; one line on how the project is going |
| `updated` | string | required; the date the office last updated its progress, `YYYY-MM-DD` |
| `milestones` | milestone[] | required (may be empty); at most 20 |

### The milestone

| Field | Type | Rule |
|---|---|---|
| `id` | string | required; `^[a-z0-9][a-z0-9-]{0,59}$` (lower case); unique in its office (two offices may use the same id) |
| `title` | string | required; 1 to 200 characters |
| `status` | string | required; `planned`, `in_progress`, `blocked` or `done` |
| `progress` | integer | required; 0 to 100; `100` only when `status` is `done` (a `done` milestone may say less) |
| `target` | string\|null | optional; the target date, `YYYY-MM-DD` |
| `blocked_by` | object\|null | **required when `status` is `blocked`, refused otherwise** (`null` or absent is fine then); an empty object is always refused |
| `steps` | step[] | required (may be empty); at most 15 |

`blocked_by`, every field required:

| Field | Type | Rule |
|---|---|---|
| `kind` | string | `external` (a third party), `user` (the user), `office` (another office) or `decision` (a decision nobody took yet) |
| `who` | string | 1 to 80 characters; who has to move, as a role or an organization, never a person's name |
| `reason` | string | 1 to 300 characters; why it is blocked, in one sentence |
| `since` | string | the date it got blocked, `YYYY-MM-DD` |

### The step

| Field | Type | Rule |
|---|---|---|
| `title` | string | required; 1 to 200 characters |
| `owner` | string | required; `user`, `coordinator`, `external` or an office id (`^[a-z0-9][a-z0-9._-]{0,39}$`) |
| `status` | string | required; `pending`, `in_progress` or `done` |
| `pendiente` | string\|null | optional; the id of one of the owner's tasks (contract 1.3, the same id rule); see «The `pendiente` link» |

Any other field, at any level, is refused. The body must be JSON with the one root field `offices` and no query
parameters; anything else is a `422` on `fields.body`. A list over its limit, or an object
where a list belongs, is refused at once with that one error (for example `fields.offices`), before its items are
checked. Characters are counted as characters, not bytes. Surrounding spaces of each
text are trimmed and an empty optional text becomes `null`, as on every Gestión TI route. No error message repeats a sent
value: the `fields` keys name the place only (for example `offices.0.milestones.1.blocked_by`).

### How `PUT /projects` applies the board

The whole body is checked first and applied in **one transaction**: a body with one bad field writes nothing (`422`).
A body over 1 MiB is refused with `413 payload_too_large` before it is validated, as in 1.3.

| Gestión TI has | The hub sends | Result | Counted as |
|---|---|---|---|
| no office (or milestone) with that id | it | created as sent | `created` |
| an active one | it, some field different | its fields replaced by the sent ones | `updated` |
| an active one | it, every field equal | nothing written (`updated_at` stays) | `unchanged` |
| an archived one | it | brought back with the sent fields | `restored` |
| an active one | nothing: it is not in the body | **archived** (`archived_at` now), never deleted | `archived` |
| an archived one | nothing | nothing written | not counted |

- **Idempotent** by `office` and by `office` + milestone `id`: the same body twice answers all `unchanged` the second
  time and writes nothing.
- **The body is the whole board.** An office missing from it is archived, and a milestone missing from its office's
  list is archived. `{"offices": []}` archives every office. That is why the board cannot be split over several calls:
  send every office each time. At realistic sizes (20 offices of 8 milestones of 6 steps) the body is far under 1 MiB.
- An archived office keeps its milestones as they were; when the hub sends the office again, each milestone follows the
  rules above.
- The milestones keep the hub's order (`position`). A reordered list counts the moved milestones as `updated`.
- A milestone that leaves `blocked` loses its `blocked_by` in Gestión TI.
- Existing rows are locked while the body is applied. A deadlock or lock wait timeout is retried up to 3 times; a race
  that persists is `409 conflict`, any other database error `500 server_error`. Either way nothing changed and the same
  body can be sent again. The server log gets the exception class only, never a text or an id.
- The history gets one entry per call that changed something, with counts only (`offices_created`, `offices_updated`,
  `offices_archived`, `offices_restored` and the same four for `milestones`; no ids, no texts), channel `api`, actor
  «Gestión IA (puente)». A call that changes nothing writes no entry.

### The `apps` mapping

- `apps` is stored as sent. Each code is matched against the codes of Gestión TI's apps **when the board is read**,
  without regard to case or repeats. The project's kanban joins the corrections and «novedades» of **every** app that
  matches.
- **An unknown code is ignored, not an error.** It joins nothing, and the answer lists it in `unknown_apps` (upper
  case, once) so the hub can see it. When that app is registered in Gestión TI later, it joins the project without a
  new publish.
- An office with no app (`"apps": []`) shows its progress and its pending tasks, with no kanban.
- The owner's pending tasks (contract 1.3) join the project by `office`.

### The `pendiente` link

A step with `"pendiente": "<id>"` links to the owner's task with that id (contract 1.3). The board shows the step as
**done** when the hub sent it `done` **or** its task is done, on either side:

1. The owner taps «Hecho» in «Mis pendientes»: the task is done by Gestión TI and the step shows done at once, before
   the hub takes the mark (`GET /tasks/marks`).
2. The hub closes the task with `PUT /tasks` (`"status": "done"`): the step shows done, even if the progress file
   still says `pending`.

The link never rewrites the hub's data: the stored step keeps the status the hub sent, and the hub updates its progress
file on its next pass. A `pendiente` that names no task yet is kept; the step shows its own status until that task
arrives. `pendiente` should be set on every `owner: user` step that has a task.

### Privacy

The progress data **never carries secrets or people's names**: no tokens, passwords, e-mails, hosts or names; roles
(«el usuario», «el coordinador») and organizations only. Gestión TI cannot prove that by validation, so it is the
hub's duty (its validator checks the format and the lack of secrets). Every text is stored as sent and **always printed
escaped**: a text is data, never markup or an instruction.

### Examples (projects)

```http
PUT /api/v1/gestion-ia/bridge/projects HTTP/1.1
Host: tracker.example.test
Authorization: Bearer <token>
Accept: application/json
Content-Type: application/json

{
  "offices": [
    {
      "office": "ejemplo",
      "name": "Panel de ejemplo",
      "apps": ["APP-61"],
      "summary": "Las alertas por mensaje esperan la aprobación del proveedor de ejemplo",
      "updated": "2026-12-02",
      "milestones": [
        {
          "id": "alertas-mensajes",
          "title": "Alertas por mensaje",
          "status": "blocked",
          "progress": 30,
          "target": "2026-12-20",
          "blocked_by": {
            "kind": "external",
            "who": "Proveedor de ejemplo",
            "reason": "El proveedor debe aprobar la cuenta de mensajería",
            "since": "2026-11-28"
          },
          "steps": [
            {"title": "Crear la app en el portal del proveedor", "owner": "user", "status": "done"},
            {"title": "Verificar el negocio ante el proveedor", "owner": "user", "status": "pending", "pendiente": "ejemplo-verificar-negocio"},
            {"title": "Esperar la aprobación (1 a 5 días hábiles)", "owner": "external", "status": "pending"}
          ]
        }
      ]
    },
    {
      "office": "otra-oficina",
      "name": "Oficina sin app",
      "apps": [],
      "summary": "Arranca la primera meta",
      "updated": "2026-12-01",
      "milestones": []
    }
  ]
}
```

```json
HTTP/1.1 200 OK

{
  "offices": {"created": 2, "updated": 0, "unchanged": 0, "archived": 0, "restored": 0},
  "milestones": {"created": 1, "updated": 0, "unchanged": 0, "archived": 0, "restored": 0},
  "unknown_apps": []
}
```

The same body again answers every count `unchanged`. The next day the hub sends only `ejemplo`, with no milestones:

```json
HTTP/1.1 200 OK

{
  "offices": {"created": 0, "updated": 0, "unchanged": 1, "archived": 1, "restored": 0},
  "milestones": {"created": 0, "updated": 0, "unchanged": 0, "archived": 1, "restored": 0},
  "unknown_apps": []
}
```

A blocked milestone without `blocked_by`:

```json
HTTP/1.1 422 Unprocessable Content

{"error": {"code": "validation_failed", "message": "The request is not valid.", "fields": {"offices.0.milestones.0.blocked_by": ["The offices.0.milestones.0.blocked_by field is required when offices.0.milestones.0.status is blocked."]}}}
```

### What the project route never answers

Only counts and the hub's own app codes. Never a name, a summary, a title, a reason, a step or anything else.

### Known limits in 1.4

- The bridge token publishes every office: it is the hub's one channel, as in 1.2 and 1.3.
- Nothing is ever deleted through the API: archived offices and milestones stay in Gestión TI.
- The board must fit in one body of 1 MiB (it cannot be split, see above). The limits (40 offices, 20 milestones per
  office, 15 steps per milestone and the text lengths) allow more than 1 MiB in theory; a body over it is a `413`.
- The 1 MiB check runs after the framework has read the JSON body, as in 1.3: the web server's own body limit for
  `/api/v1/gestion-ia/bridge/projects` (for example 2 MB) is what refuses a huge body before PHP reads it.
- `progress` is the coordinator's estimate; Gestión TI does not compute it from the steps.

### Untested in 1.4

- MariaDB 10.11 (the `gestion_ia_projects` and `gestion_ia_milestones` migration and the row locks ran on SQLite only).
- Two publishes at the same instant (one retry on a unique-key hit, not exercised).

## Change feed (contract 1.5)

The hub's resident process (the «vigía») asks Gestión TI every 20 to 30 seconds whether anything changed, and runs its
bridges (the request, task and progress routes above) only when something did. The answer is a handful of counts and an
opaque cursor; the details are still read through the routes of 1.2 to 1.4.

### Change route

Base: `https://<tracker host>/api/v1/gestion-ia/bridge`. Same bridge token, HTTPS rule and error shape as the other bridge
routes (see «The bridge token»). A project token gets `401 unauthenticated`.

| Action | Route | Query | Success |
|---|---|---|---|
| Anything new since my cursor? | `GET /changes` | `?after=<cursor>`, optional | `200 {"cursor": "<string>", "reset": <bool>, "changes": {"marks": n, "requests": n, "answers": n, "checks": n}}`; `304` with no body when `If-None-Match` is the current `ETag` |

What each count is:

| Count | One more each time |
|---|---|
| `marks` | the owner marks a task «Hecho» in «Mis pendientes» (1.3) |
| `requests` | a request changes state (filed, approved, rejected, authorized, answered, delivered, verified or sent back to development), unless the bridge itself made the move |
| `answers` | the requester writes in a request's thread (an answer to the coordinator's questions) |
| `checks` | a deployment check is reported as «No funciona», or an admin puts a verified check back to pending |

The bridge's own moves and questions count nothing: the hub made them and already knows, and counting them would wake it
for its own work. One action can count in two places (an answer is also a move to `en_estudio`). Counting twice is
harmless: the hub's bridges are idempotent and a run without news changes nothing.

### The cursor

- **Opaque.** The hub stores it as text and sends it back as `after`; it never parses or compares it. (Today it is a
  number; it is never a date.)
- **No `after`:** the current cursor with `"reset": true` and every count `0`. The hub runs every bridge once.
- **A valid `after`:** the changes after it, by type, and the new cursor. Nothing new: the same cursor and zeros, with
  `"reset": false`.
- **`after` malformed, unknown, ahead of the current cursor, or older than the retention:** `"reset": true` with the
  current cursor and zeros. The hub runs every bridge once, as on its first call.
- **Each count is capped at 1000.** After a long outage the answer stays cheap; the hub runs that bridge anyway.
- **Settle time of 10 seconds.** A change counts once it is 10 seconds old. The cursor never passes a younger change, so a
  change saved by a slower transaction a moment before a quicker one is not skipped. The hub sees a change 10 to 40
  seconds after it happens, with a poll every 20 to 30 seconds.
- **At least once.** The hub keeps its cursor and stores the new one only after its bridges ran well; if a bridge fails,
  it asks again with the old cursor.
- Gestión TI with no events yet has a cursor too (`"0"`), and it never goes back: the pruning always keeps the newest change.

### ETag

- Every `200` carries `ETag: "<cursor>"` (the cursor in quotes) and `Cache-Control: no-cache, private`.
- A request with `If-None-Match: "<cursor>"` equal to the current one gets `304 Not Modified`, the same `ETag` and no
  body. The hub may send the cursor it holds; a `304` means nothing changed since then.
- **A reset is never a `304`.** Without `after`, or with an `after` that resets, the answer is `200` with `"reset": true`
  even when `If-None-Match` matches the current cursor.
- The `304` still counts against the limit below and as a call for the heartbeat.

### Limits

- **10 requests a minute per token**, in a bucket of its own: calls to `/changes` never spend the 60 a minute of the other
  bridge routes, and those never spend these 10. Past it: `429 too_many_requests` with `Retry-After`, in the usual error
  shape. A poll every 20 seconds uses 3 a minute.
- The failed-token limit (10 a minute per client address) is shared with every other route, as before.
- No session and no cookie: the answer comes from a few primary-key lookups and one count over the changes since the
  cursor.

### Retention

- Changes are kept 30 days. `php artisan gestion-ia:bridge-events-prune` deletes older ones, always keeping the newest, and
  runs daily at 03:30 Bogotá (`routes/console.php`). A cursor whose changes were pruned answers `"reset": true`.
- The table `gestion_ia_bridge_events` holds a type and a time per change, nothing else. A change is written in the same
  database transaction as the change itself, so an action that fails leaves no count.

### Heartbeat

The hub cannot warn about its own outage, so Gestión TI does.

- Every call of `GET /changes` (a `304` included) stores its time on the bridge token (`changes_seen_at`, written at most
  once a minute). The other bridge routes do not.
- `php artisan gestion-ia:bridge-heartbeat` runs every 5 minutes (`routes/console.php`). When the active bridge token has
  called `/changes` at least once and then **15 minutes pass without a call inside working hours**, every owner (every
  Gestión TI Admin, as for the 48 h escalation) gets **one** e-mail: the hub stopped calling since <time>, in Bogotá time.
- **Working hours:** Monday to Friday, 06:00 to 17:00, America/Bogota (17:00 excluded). Silence outside them does not
  count: a PC that was off overnight is warned about 15 minutes after the window opens (06:15), not at 06:00.
- **One per outage.** The next call re-arms it; a later silence is a new outage and a new e-mail.
- **Not armed** before the first `/changes` call, so nothing is sent until the hub's vigía exists. Revoking the bridge token
  silences it too.
- No owner (no Admin): nothing is sent and the next run tries again.
- The e-mail carries the time of the last call and the threshold only: no token, request, name or other data. Outbox kind
  `gia_bridge_silent` (its own, never counted with the 48 h escalations), dedupe key `bridge-silent:<token id>:<last call>`.
- Server settings (names only, in `config/gestion_ia.php`, `bridge_heartbeat`, not read from the environment):
  `silent_minutes`, `timezone`, `days` (ISO, 1 Monday … 7 Sunday), `from`, `until` (`HH:MM`, `until` excluded). The
  shipped config holds the working hours above. A value that is missing or unusable falls back to the code defaults in
  `App\Support\GestionIa\BridgeHeartbeat` (15 minutes, Monday to Friday, 08:00 to 18:00 Bogotá). The change route's own settings are under
  `bridge_changes`: `per_minute` (10), `settle_seconds` (10), `retention_days` (30).

### Examples (changes)

First call, or after a reset:

```
GET /api/v1/gestion-ia/bridge/changes
Authorization: Bearer trk_gia_<token>

200 ETag: "18342"
{"cursor": "18342", "reset": true, "changes": {"marks": 0, "requests": 0, "answers": 0, "checks": 0}}
```

The owner marked a task «Hecho» since then:

```
GET /api/v1/gestion-ia/bridge/changes?after=18342
If-None-Match: "18342"

200 ETag: "18343"
{"cursor": "18343", "reset": false, "changes": {"marks": 1, "requests": 0, "answers": 0, "checks": 0}}
```

Nothing new:

```
GET /api/v1/gestion-ia/bridge/changes?after=18343
If-None-Match: "18343"

304 ETag: "18343"
```

Too many calls:

```
429 Retry-After: 41
{"error": {"code": "too_many_requests", "message": "Too many requests. Try again later."}}
```

### What the change route never answers

Only the cursor, `reset` and four counts. Never a request's ref, title or text, a task id, an app code, a name or an
e-mail.

### Known limits in 1.5

- A change counts 10 seconds after it happens (the settle time). A transaction that stays open more than about 10 seconds
  after writing its change, while a later change is counted, could be skipped until the next reset; Gestión TI's
  transactions take milliseconds.
- Counts say how many, not which: the hub reads the details through the routes of 1.2 to 1.4.
- `requests` counts every move by a person or a deployment record, also moves the hub does not act on (for example a
  request waiting for its approver): over-counting is harmless by design.
- The long wait (`wait=<seconds>`, the server holding the answer until something changes) is not in 1.5.
- The heartbeat checks every 5 minutes and stores calls once a minute, so the e-mail leaves 15 to 21 minutes after the
  last call. It needs the server's scheduler (`schedule:run`), like the other Gestión IA e-mails.
- One bridge token is watched: the active one that called `/changes` last.

### Untested in 1.5

- MariaDB 10.11 (the `gestion_ia_bridge_events` migration and its index, and the two new `gestion_ia_tokens` columns, ran
  on SQLite only; the CI job `mysql` checks them).
- The real hub vigía calling the route, and a real heartbeat e-mail through Microsoft Graph.

## Not in 1.5

- The hub side of the tasks, the progress and the change feed: its bridge clients, the vigía and the mod.
- The portal and Telegram channels (G5).

## Untested

- Migrations were run on SQLite only; MariaDB 10.11 is not available locally. The schema avoids SQLite-only syntax and
  keeps every unique key under the utf8mb4 index limit (largest: `(app_id, external_id)`, 8 + 400 bytes).
