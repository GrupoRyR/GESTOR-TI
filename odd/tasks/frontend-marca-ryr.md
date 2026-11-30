# Feature: frontend-marca-ryr (move the app front end to the marca-ryr glass kit, plus board status moves)

Status: approved by the user on 2026-11-09, DONE locally (T11-T14), nothing deployed · Engram mirror: `odd/frontend-marca-ryr/tasks` (project `tracker_apps`)

## Objective

Bring the app's front end to the `marca-ryr` skill (Segurex/SDC glass kit), and let people move an app between states from the board.

## Problem

- Signed-in pages show no photos: `resources/css/tracker.css` still carries a stale "DEVIATION" block (`--g-photo: none`) written before the photos existed in the project.
- The header shows the app name as text; the kit asks for the One logo plus the company logo on company screens.
- The kit copied into the project is the older `liquid-glass-ryr` one; `marca-ryr` fixes neutral-by-default tokens, still-ticker wrapping and the sign-in glass returning at 56 s.
- The board is read-only; a status change needs the edit form.

## Approved decisions (user, 2026-11-09, after local verification pages)

1. `data-brand` stays the signed-in user's company; a user without a company is neutral (no photo).
2. Photos return on signed-in pages: drop the override in `tracker.css`, update `TrackerBrandAndPerformanceTest` (line 48).
3. Header: One logo (color in light, cristal in dark) plus the company logo only on company screens; favicon `one-favicon.svg`.
4. Board cards get a "Mover a..." menu: a no-JavaScript `<details>` with real form buttons (POST); drag-and-drop is a later addition, not part of this feature.

Kit gaps found during verification, to fix when applying it: `.g-btn--ink` is missing from `marca-ryr/assets/css/vitrina.css` (copy it from the project's current `vitrina.css`); `.g-btn--primary` fixes `color: #fff` (use `color: var(--brand-button-fg, #fff)`); the project's `brand-tokens.css` is the old v2 file where neutral falls back to orange (replace with the skill's `tokens.css`).

## Constraints

- Rules of the skill `marca-ryr` (SKILL.md Hard Rules): one company per screen, Helvetica/Arial, glass 84-92 %, no new color or opacity without a measured ratio written in a comment, 2 px focus, core behavior without JS, UI in neutral Spanish, code in English.
- CSP forbids inline styles and requires nonces for inline scripts: no `style=""` in views.
- No Node on the server: `public/build` is compiled by `scripts/release/build.sh` at release time. It is git-ignored (`.gitignore:17`), so it is never committed; run `npm run build` locally to look at changes.
- Do not touch other apps, `.env.example`, or anything remote (no SSH, push, deploy).
- Commits: conventional, no attribution lines.
- Verification pages (local, may be gone): scratchpad `verificacion/` served on 127.0.0.1:8791. They are the approved reference.

## Tasks

- [x] T11 Kit sync: `tokens.css` (renamed from `brand-tokens.css`), `glass.css` and `vitrina.css` copied from the skill with the three kit-gap fixes; `theme.js` was already identical and `header.js` is kept (the skill's only adds the assistant button, which this app does not have); photos override removed; the 8 photos replaced with the skill's (the project's planta-1 pair was over the catalog limits); tests updated. Route: delegated writer (fork). Evidence: `npm run build` ok (app.css 70.98 kB, 14.12 kB gzip); brand test now checks photos per brand and that every `/images/glass/*` url exists and stays within 186 000 / 90 000 B (a missing photo makes it fail: checked); `node --test tests/js` 17/17; `pint` passes; full suite green. Commit evidence: `d1774fc`
- [x] T12 Header logos and favicon: One `<picture>` (cristal for dark through a `<source media>` that theme.js rewrites, color by default) on every page; Segurex (color / blanco in dark) or SDC (on the white plate in dark, class `.t-plate`) only for users of that company; guests, users without a company and error pages get none; app name as text hidden below xl; `one-favicon.svg` plus `favicon.ico` fallback; the six logo files copied to `public/images/brand/` (e-mail assets untouched); login keeps its own project mark. Route: delegated writer (fork). Evidence: new `HeaderLogosTest` (7 tests: picture and dark source, alt on every logo, company logo per brand and absent for neutral/guest/404, no `style=` in the header, favicon links, file dimensions and weights); header rendered with the real built CSS for Segurex and Derivados in dark (One cristal, Segurex blanco, SDC on the plate); full suite 2312 passed, `pint` and `node --test` pass. Note: a first version used a Tailwind class with `--brand-plate` in the markup and broke two tests that forbid printing `--brand-*` in pages, so the plate is a CSS class. Commit evidence: `c165c51`
- [x] T13 "Mover a..." on board cards: `POST /apps/{code}/estado` (`apps.status.update`, `AppStatusController`, throttle `app-writes`), ability `update` (same as the edit form: status is an ordinary field there), only the `status` column written through the model so the observer audits old/new (history timeline and digest read it), `to` as the target field (never `status`: the page's status filter lives in the URL), compare-and-set on the status the card was drawn with (`from`) under a row lock instead of the edit form's `updated_at` version (a move should not fail because an unrelated field was edited), same-status no-op with a neutral flash, redirect to the board with the same filters, banner `role="status"` / `role="alert"` on the board; menu on board cards only for who may edit (`<details data-menu>`, POST forms with CSRF, 44 px, sr-only "Mover APP-05 a…"). Route: delegated writer (fork), two work units. Evidence: `TrackerStatusMoveTest` (14: move + audit old/new, only status changes also for Producción, owner own/other, reader 403, guest redirect, unknown/missing/array target, filter `status` never the target, no-op, stale card refused, redirect keeps filters, escaped flash, alert, timeline, throttle) and `TrackerStatusMenuTest` (4: forms with CSRF and hidden fields, unique ids and no `style=`, no menu for readers or in list view, owner only on own cards); menu rendered with the real built CSS (open menu overlays the next column, rows 44 px); README updated; full suite 2330 passed, `pint` and `node --test` pass. Commit evidence: `d5d581a` (backend and flash), `8871e90` (menu UI, CSS, README)
- [x] T14 Checks, done on the REAL app (artisan serve on a throwaway sqlite file with the 23 seeded apps, one user per brand plus a reader, sessions issued by a scratch script outside the repo) in the built-in browser. Seen: Segurex light desktop list, dark desktop board with the menu open and one real move (APP-04 Pendiente to En desarrollo: banner, KPIs 11/12/10, history line 'Estado: Pendiente → En desarrollo'), light 375 board, form and detail in dark 375; Derivados dark 375 (small photo, SDC logo on the white plate, One cristal); neutral light desktop and dark 375 (no photo, One only, ink primary button, light button with dark text in dark); reader board (no menus, no create button); 404 and sign-in (dark 375, desktop light), sign-in glass back at 56 s (blur at 65 s, slides at opacity 0). Checks: no horizontal scroll at 375, all logos/photos 200, only the active scheme's logo variants download, no console errors or CSP violations, keyboard focus ring visible on the menu rows, menu rows and summary 44 px. One real bug found and fixed: signed-in users saw the 404/429 pages in their company brand (photo, logo, orange button); errors are neutral in the kit, so the layout got a `neutral` prop on the 4xx views (`79a2a57`, test added). Not verified: reduced-motion on the real sign-in (the built-in tools cannot emulate it and Playwright is not allowed inside the repo; verified before on the reference pages with the same CSS), Lighthouse (no local install, no downloads allowed: pendiente), Safari/iOS, a screen reader. Removed the unused `logo-segurex-blanco.png` (identical to the catalog's `segurex-blanco.png`) and `logo-sdc.png` after a grep of code, tests and docs; README updated. Full suite 2331 passed, `pint` and `node --test` (17) pass, `npm run build` ok. Commit evidence: `79a2a57` (fix), `7bfa172` (README, logo cleanup)

## Delivery

No remote and no pull requests in this project (see `odd/tasks/tracker-apps.md`): work-unit commits on `main`, one per task. Forecast about 700 authored changed lines excluding the vendored kit files and the compiled build; the work units are already split by behavior. Nothing is deployed until the user asks.

## Acceptance

- Photos visible on signed-in company pages and absent in neutral; sign-in unchanged in behavior.
- One logo and the company logo present with `alt`; no name-as-text logo.
- A user with permission can move an app to another state from the board without JavaScript; the change is audited and the board shows it; a user without permission cannot.
- Full test suite and `pint` pass; no contrast regression for new colors (ratios in comments).

## Progress and next step

T11, T12, T13 and T14 done on 2026-11-09: the feature is finished locally. On 2026-11-10 the user ran `deploy.sh --execute` for release `20261110T021435Z-385a5891c21b` (commit `385a589`): backup `pre-migrate-20261110T021435Z-385a5891c21b-120729-1562625458.sql.gz` (18 755 bytes), "Nothing to migrate", preflight 22/22, `current` switched, `/up` 200, old releases pruned (rollback: `bash scripts/release/rollback.sh --execute`; it does not undo migrations).
Smoke checks from outside (curl, 2026-11-10): `/up` and `/login` 200 with HSTS and CSP; built CSS and header JS 200; the 8 glass photos referenced by the CSS, the One/Segurex/SDC logos, the favicon SVG and the e-mail header image (29 052 B) all 200. Not looked at: signed-in pages on production (needs a sign-in), a real e-mail header, Lighthouse mobile.
Known leftover: `public/favicon.ico` is the Laravel skeleton file, 0 bytes, so the `.ico` fallback is blank (the SVG favicon is the real one).
Known residuals: Lighthouse pendiente; reduced motion not re-checked on the real sign-in; the sign-in keeps the project's own mark in its card while its top bar shows One (intended, the user asked for that mark); glass.css still carries the skill's assistant and admin sections (unused, copied verbatim so future syncs stay a plain copy); drag and drop on the board was left out on purpose (the menu works without JavaScript).
