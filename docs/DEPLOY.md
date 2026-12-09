# Manual SSH release runbook (cPanel, no Git on the server)

How to put this Laravel 13 app on a GoDaddy-style shared cPanel host and keep releasing it: build a package on your PC, upload it over SSH, switch a `current` symlink, roll back with one command. Written for the person who runs the release and for whoever reviews the plan before the first one.

> **Status: nothing here has been run against a real server.** The scripts were exercised only in dry-run mode, against stubbed `ssh`/`scp`, and against a fixture repository (see [section 13](#13-what-was-verified-and-what-was-not)). Every step that touches the host is marked **to verify** until you have done it once.

## 0. Quick path

1. Provide the values in [section 2](#2-what-you-must-provide-before-the-first-deploy).
2. One-time setup in cPanel and on the server: [section 5](#5-first-install-checklist) (domain, PHP 8.3, database, SSH key, `shared/.env`).
3. On your PC: `bash scripts/release/build.sh` builds `dist/tracker-apps-<gitsha>-<UTC stamp>.tar.gz`.
4. Read the plan: `bash scripts/release/deploy.sh --first-install` (dry run, runs nothing).
5. Run it for real, once, when you are ready: `bash scripts/release/deploy.sh --first-install --execute`.
6. Finish the install on the server (tenants, admin, Document Root, cron): [5.6](#56-after-the-first-deploy).
7. Every later release: [section 6](#6-routine-release). Go back: [section 8](#8-rollback).

Scripts: `scripts/release/build.sh` (local), `deploy.sh` and `rollback.sh` (dry run unless `--execute`), `deploy.conf.example` (copy to the untracked `deploy.conf`).

**Convention.** In commands that run on the server, `$PHP` is the host's PHP 8.3 command-line binary, the same value as `PHP_BIN` ([7.1](#71-the-php-binary)); set it once per SSH session, for example `PHP=/usr/local/bin/ea-php83`. A bare `php` on a shared host may be an older version. Commands that run on your PC (such as `php artisan key:generate --show`) use your local PHP.

## 1. Scope and non-goals

| In scope | Not in scope |
| --- | --- |
| Build a production package locally, upload it with `scp`, run it as a new release folder | Git on the server, a GitHub deploy key, CI/CD, any Node on the server |
| Atomic switch of a `current` symlink, one-command rollback of the code | Automatic rollback of database migrations |
| `mysqldump` before every `migrate`, health check after every switch | Off-site backup storage (advice only, [section 9](#9-backups-and-retention)) |
| First-install checklist, cron lines, smoke checks, troubleshooting | Provisioning cPanel itself, DNS, the Entra/Exchange setup (listed in section 2 because the app needs them) |
| Key-based SSH only; secrets only in the server `.env` | Passwords anywhere in scripts, chat or the repository |

**Rules the scripts follow.** Dry run is the default and calls no remote command. `--execute` needs a complete configuration with no placeholder left. Nothing is read from or written to `.env` on your PC. Database credentials are read on the server by the app itself and never travel on a command line.

## 2. What you must provide before the first deploy

| # | Item | Used for | Notes |
| --- | --- | --- | --- |
| Q1b | SSH alias or host, cPanel user, app folder in the home directory, domain or subdomain | `deploy.conf`, cron lines, the cPanel domain | Example shapes: `ssh` alias `cpanel-segurex`, folder `tracker-apps`, host `apps.<your-domain>`. Enable SSH access for the account in the hosting panel first (**to verify**: some GoDaddy plans use a jailed shell). |
| Q5 | Service mailbox address (Segurex tenant) and the domain/subdomain | `MAIL_GRAPH_MAILBOX`, `APP_URL`, `MICROSOFT_REDIRECT_URI` | The mailbox is also the Reply-To of every e-mail. |
| Entra | App registration in the **Segurex** tenant with application permissions `Mail.Send` and `Mail.Read` (admin consent) restricted to the mailbox by an **Application Access Policy** (`New-ApplicationAccessPolicy ... -AccessRight RestrictAccess`, [README](../README.md#outgoing-email-microsoft-graph)) | `GRAPH_TENANT_ID`, `GRAPH_CLIENT_ID`, `GRAPH_CLIENT_SECRET` | `Mail.Read` is needed only for replies; with inbound off you can start with `Mail.Send` alone. Policy changes can take a while to propagate. |
| Sign-in | App registration for sign-in (may be the same one): multi-tenant, Web redirect URI equal to `MICROSOFT_REDIRECT_URI`, delegated `openid profile email` | `MICROSOFT_CLIENT_ID`, `MICROSOFT_CLIENT_SECRET`, `MICROSOFT_REDIRECT_URI` | The client secret **value**, not its id. |
| Q6 | The Derivados tenant admin grants consent for the multi-tenant app | Sign-in from `derivadoscol.com` | Until then Derivados users cannot sign in. Segurex works without it. |
| Tenants | The two tenant GUIDs (Segurex, Derivados) | `companies:set-tenant` | Not secrets, but keep them out of chat habits: they are the sign-in allow-list. |
| Admin | Name and e-mail of the first administrator | `users:create-admin` | One person with an identity in each tenant is one user. |
| Database | Name, user and password created in cPanel (prefix `<cpanel-user>_`) | `DB_*` | Password goes only into `shared/.env`. |
| PHP | The PHP 8.3 command-line binary on the host (for example `/usr/local/bin/ea-php83`) | `PHP_BIN`, cron lines | **To verify** on your host: see [7.1](#71-the-php-binary). |

## 3. Target layout on the server

```text
~/<app-folder>/                     REMOTE_BASE
  releases/
    20261105T120000Z-0123456789ab/  one folder per release (UTC stamp - git sha)
      .env      -> ../../shared/.env        symlink
      storage   -> ../../shared/storage     symlink
      bootstrap/cache/                      per release: config, route, event caches built here
      public/                               the only folder the web server may serve
  shared/
    .env                            the only copy of the secrets, chmod 600
    storage/                        logs, sessions, cache files and the pictures of corrections (app/private/corrections) survive releases
  backups/                          pre-migrate-<release>.sql.gz (chmod 700)
  incoming/                         uploaded archives, removed after a good release
  current -> releases/<newest>      symlink, switched atomically
```

### 3.1 Document Root: decision

| Option | What it is | Verdict |
| --- | --- | --- |
| **A. Document Root = `<app-folder>/current/public`** (recommended) | cPanel » Domains » Manage » Document Root, relative to the home directory, no leading `/home/<user>/` | The switch is one `mv -T`, nothing else is copied, `.env`, `vendor` and the code are never under the served folder. **Risk (to verify):** the host must accept a symlinked path and Apache must follow it (`FollowSymLinks`, or `SymLinksIfOwnerMatch` which holds here because you own both). After a switch, PHP's realpath cache can keep serving the old release for up to about two minutes. |
| B1. The Document Root cannot be changed (main domain `public_html`) | Keep `public_html/` as a real folder with: a copy of `public/.htaccess`, symlinks `public_html/build -> ../<app-folder>/current/public/build` (and `images`, `favicon.ico`, `robots.txt`) and a small `public_html/index.php` that requires `/home/<user>/<app-folder>/current/vendor/autoload.php` and `.../current/bootstrap/app.php` by absolute path | Works without changing the domain, but it is **several moving parts**: a stub that can drift from `public/index.php` after a framework upgrade (diff it on every release), symlinks that must be recreated if a new top-level public file appears, and the maintenance check (`storage/framework/maintenance.php`) must point into `current` too. Use only if A is impossible. |
| B2. The host forbids symlinks altogether | Copy `public/` into `public_html/` on every release and use the same absolute-path `index.php` as B1, pointing at a **fixed** application folder (no `current`) | The atomic switch is lost: during the copy the site is half old, half new. Put the site in maintenance mode around the copy. Last resort; `rollback.sh` does not cover it. |

Neither fallback is implemented by the scripts; they are described here so the decision is made before the first deploy. Create the (sub)domain **with a temporary Document Root** such as `<app-folder>/placeholder`, because cPanel creates that folder, and a real folder named `current` would block the symlink (`mv -T` refuses to replace a directory, on purpose). Point it at `current/public` after the first deploy ([5.6](#56-after-the-first-deploy)).

## 4. Server `.env` reference

Create `shared/.env` by hand on the server. **Never commit it, never paste it into chat.** Values below are safe examples; replace every angle-bracket value. Do not copy a development `.env` or `.env.example` unchanged: it holds development defaults (debug on, local database). When a key appears twice, the last one wins; keep each key once.

### 4.1 App

| Key | Meaning | Safe example |
| --- | --- | --- |
| `APP_NAME` | Shown in the app; quote it if it has spaces or accents | `"Implementación de Apps"` |
| `APP_ENV` | Must be `production` (preflight fails otherwise) | `production` |
| `APP_DEBUG` | Must be `false` | `false` |
| `APP_URL` | https, no trailing slash, not a local host. E-mail links are built from it | `https://<app-host>` |
| `APP_KEY` | Encryption and reply-tag key. Generate once, see [5.3](#53-sharedenv-and-the-app-key) | `base64:<44 characters>` |
| `LOG_STACK` | Which log channels the default stack writes to. `daily` rotates files | `daily` |
| `LOG_LEVEL` | Minimum level written | `warning` |
| `LOG_DAILY_DAYS` | Days of daily logs kept | `14` |

### 4.2 Database

| Key | Meaning | Safe example |
| --- | --- | --- |
| `DB_CONNECTION` | MariaDB 10.11 in production | `mariadb` |
| `DB_HOST` | On cPanel usually `localhost` | `localhost` |
| `DB_PORT` | Default MariaDB port | `3306` |
| `DB_DATABASE` | Created in cPanel, with the `<cpanel-user>_` prefix | `<cpanel-user>_tracker` |
| `DB_USERNAME` | Created in cPanel | `<cpanel-user>_tracker` |
| `DB_PASSWORD` | Secret. Only in this file | `<generated password>` |
| `DB_SOCKET` | Only if the host requires a socket instead of a host/port | *(leave unset)* |

Leave `DB_URL` unset: when it is present it overrides the keys above, and the backup step reads those keys.

### 4.3 Session, cache and queue

| Key | Meaning | Safe example |
| --- | --- | --- |
| `SESSION_DRIVER` | `database` (the `sessions` table is created by the migrations). Not `array` or `null` | `database` |
| `SESSION_LIFETIME` | Minutes | `120` |
| `SESSION_SECURE_COOKIE` | Defaults to true when `APP_URL` is https; set explicitly for clarity | `true` |
| `CACHE_STORE` | `database` (the `cache` table exists). The digest markers and the reply cursor live here; `array` or `null` make preflight fail | `database` |
| `QUEUE_CONNECTION` | `database` (the `jobs` table exists). The cron worker below drains it | `database` |

### 4.4 Microsoft sign-in

| Key | Meaning | Safe example |
| --- | --- | --- |
| `MICROSOFT_CLIENT_ID` | Application (client) id of the sign-in registration | `<guid>` |
| `MICROSOFT_CLIENT_SECRET` | Secret value (not the secret id) | `<secret value>` |
| `MICROSOFT_REDIRECT_URI` | Exactly the registered redirect, https, on the `APP_URL` host. Required in production | `https://<app-host>/auth/microsoft/callback` |

### 4.5 Graph mail

| Key | Meaning | Safe example |
| --- | --- | --- |
| `GRAPH_MAIL_ENABLED` | Only `true`, `1`, `on`, `yes` enable sending. Start with `false` | `false` |
| `GRAPH_TENANT_ID` | Directory (tenant) id of the Segurex tenant | `<guid>` |
| `GRAPH_CLIENT_ID` | Application (client) id with `Mail.Send` | `<guid>` |
| `GRAPH_CLIENT_SECRET` | Secret value | `<secret value>` |
| `MAIL_GRAPH_MAILBOX` | The service mailbox address (also Reply-To) | `<service-mailbox>@<domain>` |
| `GRAPH_INBOUND_ENABLED` | Replies by e-mail. **Keep `false`** until the README checklist and a live test are done | `false` |
| `GRAPH_INBOUND_REQUIRE_AUTH` | Header-authentication gate; only an explicit false turns it off. Leave unset or `true` | `true` |
| `GRAPH_INBOUND_FOLDER` | `inbox` or a Graph folder id | `inbox` |

### 4.6 Digest

| Key | Meaning | Safe example |
| --- | --- | --- |
| `DIGEST_TIME` | Default `HH:MM`, America/Bogota. An admin can override it on `/admin/envios` | `06:00` |

### 4.7 Security

| Key | Meaning | Safe example |
| --- | --- | --- |
| `TRUSTED_PROXIES` | Empty on a plain cPanel host (requests arrive from browsers). Only for a proxy you control: addresses or CIDR ranges | *(leave unset)* |
| `SECURITY_HSTS_ENABLED` | HSTS header on https responses in production. Default on | `true` |
| `SECURITY_HSTS_MAX_AGE` | Seconds; `0` sends nothing | `31536000` |
| `SECURITY_HSTS_INCLUDE_SUBDOMAINS` | Off, because the host may share the domain | `false` |

### 4.8 Starter file

```dotenv
APP_NAME="Implementación de Apps"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://<app-host>
APP_KEY=<paste the output of key:generate --show>
LOG_STACK=daily
LOG_LEVEL=warning
LOG_DAILY_DAYS=14

DB_CONNECTION=mariadb
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=<cpanel-user>_tracker
DB_USERNAME=<cpanel-user>_tracker
DB_PASSWORD=<generated password>

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database

MICROSOFT_CLIENT_ID=<guid>
MICROSOFT_CLIENT_SECRET=<secret value>
MICROSOFT_REDIRECT_URI=https://<app-host>/auth/microsoft/callback

GRAPH_MAIL_ENABLED=false
GRAPH_TENANT_ID=<guid>
GRAPH_CLIENT_ID=<guid>
GRAPH_CLIENT_SECRET=<secret value>
MAIL_GRAPH_MAILBOX=<service-mailbox>@<domain>
GRAPH_INBOUND_ENABLED=false

DIGEST_TIME=06:00

SECURITY_HSTS_ENABLED=true
SECURITY_HSTS_MAX_AGE=31536000
SECURITY_HSTS_INCLUDE_SUBDOMAINS=false
```

The settings are read when the configuration cache is built, so **an edit to `shared/.env` has no effect until you run `php artisan config:cache` in `current`** (section 10, "I changed `.env`").

## 5. First-install checklist

### 5.1 In cPanel (once)

- [ ] **Domain/subdomain.** Domains » Create; Document Root `<app-folder>/placeholder` for now ([3.1](#31-document-root-decision)).
- [ ] **HTTPS.** SSL/TLS Status » run AutoSSL for the host and wait until it is green. Do not open the site over plain http: HSTS pins https for a year.
- [ ] **PHP 8.3.** MultiPHP Manager: select PHP 8.3 for the domain (**to verify**: the host may fix one version for the whole account). Check the extensions in the PHP selector: `ctype`, `curl`, `dom`, `fileinfo`, `filter`, `hash`, `iconv`, `json`, `libxml`, `mbstring`, `openssl`, `pcre`, `pdo`, `pdo_mysql`, `session`, `tokenizer`, `xml`. They come from `composer.json` and the lock file (the framework, Guzzle, Carbon, the CSS inliner); `deploy.sh` re-checks them on the server before it uploads anything.
- [ ] **Database.** MySQL Databases: create the database (collation `utf8mb4_unicode_ci`), a user with a generated password, ALL PRIVILEGES. `TRIGGER` is needed for the audit log protection ([README](../README.md#append-only-audit-log-in-the-database)); if the host does not grant it the migration still succeeds and `app:preflight` shows a warning.
- [ ] **SSH.** Enable SSH access and authorize your public key (SSH Access). Key authentication only; the scripts use `BatchMode` and never ask for a password.

### 5.2 On your PC (once)

- [ ] Add an alias to `~/.ssh/config`: `Host <ssh-alias>`, `HostName`, `User <cpanel-user>`, `IdentityFile`, `IdentitiesOnly yes`.
- [ ] Connect once by hand (`ssh <ssh-alias>`) and check the host key fingerprint, so `BatchMode` does not fail later.
- [ ] Create the local configuration (untracked, git-ignored):

```sh
cp scripts/release/deploy.conf.example scripts/release/deploy.conf
# edit it: SSH_TARGET, REMOTE_BASE, PHP_BIN, KEEP_RELEASES, HEALTH_URL
```

```conf
SSH_TARGET=<ssh-alias>
REMOTE_BASE=/home/<cpanel-user>/<app-folder>
PHP_BIN=/usr/local/bin/ea-php83
KEEP_RELEASES=5
HEALTH_URL=https://<app-host>/up
```

`deploy.sh --execute` refuses to start while any value is missing, contains `<`, `>` or words such as `example`, or has an unsafe shape (spaces, `..`, `;`). The same names can be exported as environment variables (they win over the file); `DEPLOY_CONF` points to another file.

### 5.3 `shared/.env` and the app key

1. Generate the key **on your PC**, from the checkout, and copy it straight into the server file; it is never stored or pasted anywhere else:

```sh
php artisan key:generate --show
```

2. On the server create the folders and the file (the editor opens an empty file; paste the starter from [4.8](#48-starter-file), fill it in, save):

```sh
ssh <ssh-alias>
mkdir -p ~/<app-folder>/shared ~/<app-folder>/releases ~/<app-folder>/incoming ~/<app-folder>/backups
chmod 700 ~/<app-folder>/backups
nano ~/<app-folder>/shared/.env
chmod 600 ~/<app-folder>/shared/.env
```

3. Check it without printing secrets (this shows the non-secret keys only):

```sh
grep -n -E "^(APP_ENV|APP_DEBUG|APP_URL|DB_CONNECTION|DB_HOST|DB_DATABASE|SESSION_DRIVER|CACHE_STORE|QUEUE_CONNECTION|GRAPH_MAIL_ENABLED|GRAPH_INBOUND_ENABLED)=" ~/<app-folder>/shared/.env
```

**Decision: `APP_KEY` is set once and backed up** (password manager). Changing it signs everyone out, invalidates the cached Graph token and every reply tag in e-mails already sent (replies to them stop becoming comments). Rotation is not part of routine releases.

### 5.4 Build, then read the plan

```sh
bash scripts/release/build.sh                 # add --with-tests to run the suite first
bash scripts/release/deploy.sh --first-install --archive dist/tracker-apps-<gitsha>-<stamp>.tar.gz
```

`build.sh` refuses a dirty tree (`--allow-dirty` overrides, and the archive is then named `...-dirty-...`). It works in a **temporary copy** made from the files git knows and runs `composer install --no-dev --optimize-autoloader --no-interaction`, `npm ci` and `npm run build` there. Your working tree keeps its development `vendor/` and `node_modules/`; the alternative (running `composer install --no-dev` in place) would strip PHPUnit and Pint from your checkout and force you to reinstall them. The archive holds only what production needs; it leaves out `.env*`, `.git`, `node_modules`, `tests`, `odd`, `.atl`, `dist`, `docs`, the front-end sources in `resources/js` and `resources/css` (the compiled files are in `public/build`; only `resources/views` is read at run time), logs, sessions and every cache. It also drops, outside `vendor/`, any `*.pem`, `*.key`, `*.log`, `*.sql` (except `database/schema/*.sql`, which `migrate` can load) and `auth.json`. It adds `MANIFEST.sha256` (hash of every file) and `RELEASE_INFO` (git sha, branch, build time, PHP, composer and Node versions, and `public_build=npm|working-tree|repository` saying where the compiled front end came from), plus `<archive>.sha256` beside it. `--skip-npm` reuses the `public/build` of your working tree and is **refused when a file under `resources/` is newer than `public/build/manifest.json`**, so stale CSS cannot be shipped by accident.

**Which archive is deployed.** A real run (`--execute`) always needs an explicit `--archive <file>`; the script never picks one by itself. A dry run without `--archive` shows the newest one **by the UTC stamp in its name** (not by name: the git sha comes first and would order the files by sha) and the command to repeat. An archive built from a dirty tree (`-dirty-` in its name) needs `--allow-dirty-archive`.

Read the dry run top to bottom. It prints every command, in order, with your host and paths. Nothing has run.

### 5.5 First deploy

```sh
bash scripts/release/deploy.sh --first-install --execute --archive dist/tracker-apps-<gitsha>-<stamp>.tar.gz
```

It checks the server (PHP version, extensions, `shared/.env`), uploads, verifies, extracts, links `.env` and `storage`, puts the site in maintenance mode, takes the `mysqldump`, runs `migrate --force` **on the empty database**, builds the caches and runs `app:preflight`. `--first-install` lets exactly two preflight lines fail at this point (`company_tenant`, `admin_signin`: tenants and the admin cannot exist before the first migrate); any other FAIL aborts before the switch. It also skips the health check, because the Document Root cannot point at `current/public` yet.

Why `migrate` on an empty database: the stock `users` migration and others were edited in place before the first deploy, so a database created by an older version of them is not valid. **Never run `db:seed` on a populated database** (the inventory seeder writes only into an empty `apps` table and the company seeder upserts by slug, but do not rely on that in production), and never use `migrate:fresh` there.

### 5.6 After the first deploy

Run these on the server, in `current` (use your PHP binary):

```sh
ssh <ssh-alias>
cd ~/<app-folder>/current
$PHP artisan about --only=environment        # sanity: PHP 8.3, production, debug off
```

- [ ] **Seed once** (decision): `$PHP artisan db:seed --force` loads the two companies, the partial 23-app inventory and the two notification recipients, and sends nothing. If you do **not** want the partial inventory yet (Q2 is still open), run only the companies and recipients: `$PHP artisan db:seed --class=CompanySeeder --force` and `$PHP artisan db:seed --class=NotificationRecipientSeeder --force`.
- [ ] **Tenants.** `$PHP artisan companies:set-tenant segurex <segurex-tenant-guid>` and `$PHP artisan companies:set-tenant derivados <derivados-tenant-guid>`.
- [ ] **Administrator.** `$PHP artisan users:create-admin "<Full Name>" <admin-email>` (idempotent by e-mail; it sets no password, because sign-in is Microsoft only).
- [ ] **Document Root.** cPanel » Domains » Manage: set it to `<app-folder>/current/public`; delete `<app-folder>/placeholder`; re-run AutoSSL if the certificate is not valid for the host. Open `https://<app-host>/up` (expect 200).
- [ ] **First sign-in per tenant.** The admin signs in from the Segurex tenant and again from the Derivados tenant (once Q6 consent is granted). Each attempt lands on the "pending approval" page and creates a row in `identity_requests`. List them and approve:

```sh
$PHP artisan tinker --execute="echo json_encode(DB::table('identity_requests')->get(['id','email','tenant_id']));"
$PHP artisan identities:approve <request-id> <admin-email>
```

  After the first admin identity is linked, `/admin/identidades` does the same on screen.
- [ ] **Preflight again.** `$PHP artisan app:preflight` must now report no FAIL (a WARN for `graph_inbound` is expected, one for `audit_trigger` if the host lacks the `TRIGGER` privilege, and one for `upload_limits` while PHP still accepts less than 6 MB per upload). `$PHP artisan app:preflight --json` is the machine-readable form.
- [ ] **Cron** ([section 7](#7-cron-lines-for-cpanel)).
- [ ] **Recipients.** `$PHP artisan recipients:list` shows who receives the new-app e-mail and the digest (edit on `/admin/destinatarios`).
- [ ] **Smoke checks** ([6.3](#63-smoke-checks)).

### 5.7 Turning mail on (in this order)

1. **Look before sending.** `$PHP artisan mail:preview new-app > preview.html` prints the HTML of the new-app e-mail without sending or storing anything. Open it in a browser (the logo and links use `APP_URL`).
2. **Outgoing.** In `shared/.env` set `GRAPH_MAIL_ENABLED=true`, then `$PHP artisan config:cache`. Before creating a test app, decide who may be surprised: creating an app e-mails every active `new_app` recipient, and there is no delete route for apps. Switch off the recipients you do not want on `/admin/destinatarios` first. Create one test app, watch the e-mail arrive, and check `/admin/envios` (the outbox row must end `sent`).
3. **Digest.** `$PHP artisan digest:send --dry-run` prints the HTML and counts and writes nothing. The real one runs from the scheduler at `DIGEST_TIME` (Bogota).
4. **Inbound stays off.** `GRAPH_INBOUND_ENABLED` remains `false` until you have worked through the README checklist ["Before enabling in production"](../README.md#before-enabling-in-production) and its manual test plan against the real tenant. **Every `ignored` outcome is final**, so the first live test is run with a few messages.

## 6. Routine release

### 6.1 The commands

```sh
bash scripts/release/build.sh --with-tests                                # clean tree, tests, package in dist/
bash scripts/release/deploy.sh --archive dist/<archive>.tar.gz            # dry run: read the plan
bash scripts/release/deploy.sh --archive dist/<archive>.tar.gz --execute  # the real thing
```

### 6.2 What `deploy.sh --execute` does, in order

| # | Step | If it fails |
| --- | --- | --- |
| 1 | Verify the archive against its `.sha256` (local) | Nothing remote has run |
| 2 | Take the server lock (`mkdir <base>/.deploy.lock`): one deploy or rollback at a time | A second run stops here and says who holds it |
| 3 | Server checks: `shared/.env` exists (`chmod 600`), PHP is 8.3+, extensions loaded; with `--first-install`, `current` must not exist | Aborts, nothing uploaded |
| 4 | `scp` the archive and its checksum to `incoming/` | Aborts |
| 5 | `sha256sum --check` on the server | Aborts |
| 6 | Extract to `releases/<id>`, normalise permissions (755/644), check `MANIFEST.sha256` | The half-made release folder is removed |
| 7 | Link `shared/.env` and `shared/storage` into the release | The release folder is removed, but only if `current` does not point to it |
| 8 | `$PHP artisan down --retry=60` | Maintenance mode is lifted again |
| 9 | `mysqldump` to `backups/pre-migrate-<id>-<HHMMSS>-<random>.sql.gz`: a **new unique name every run**, written as `.partial` and renamed only after `gzip -t` (credentials read by the app on the server into a private temporary option file, deleted on exit) | Maintenance lifted; no migration ran; only this run's `.partial` is removed |
| 10 | `$PHP artisan migrate --force` | **The site is left in maintenance mode on purpose** (the schema may be half migrated). The script prints the exact `up` command, the backup path and the choices; see [8.3](#83-a-failed-or-bad-release-by-situation) |
| 11 | `config:cache`, `route:cache`, `view:cache`, `event:cache` inside the new release | Maintenance lifted; `current` untouched |
| 12 | `app:preflight --json` parsed strictly: **a FAIL, a crash or an unreadable report aborts before the switch** (`--first-install` tolerates only `company_tenant` and `admin_signin`) | Maintenance lifted; the site still serves the previous release |
| 13 | Atomic switch: `ln -sfn releases/<id> current.next && mv -T current.next current` | If the connection breaks here the script does **not** guess: it leaves the release folder, and tells you to check `readlink current` |
| 14 | `$PHP artisan up` | The script says how to lift it by hand |
| 15 | On the server: `readlink current` equals this release, `RELEASE_INFO` is printed, `$PHP current/artisan about --only=environment` boots | Aborts with the release live; roll back if it is wrong |
| 16 | `$PHP artisan queue:restart` (best effort; harmless with `--stop-when-empty` workers) | Ignored |
| 17 | Wait `HEALTH_WAIT_SECONDS` (default 120), then `curl` `HEALTH_URL` (200 expected, 5 tries) | The new release **is live**; the script prints the rollback command and exits non-zero |
| 18 | Prune: keep `KEEP_RELEASES` newest plus `current` and its predecessor; delete this run's uploaded archive | Harmless |
| 19 | Release the lock | If the connection is gone the script prints the command to remove it |

**What step 17 proves, and what it does not.** It proves the app answers 200 at `HEALTH_URL` after the wait. It does **not** prove that the new release is the one answering: PHP's realpath cache and OPcache can keep serving the old release after the switch (default `realpath_cache_ttl` is 120 s), and `/up` carries no release identity. Step 15 proves the CLI of the new release is in place, and the smoke checks below are the real confirmation. Making the running release identifiable over HTTP needs a small change in the application (for example a release id in a response header) and is a follow-up, not something the scripts can do.

The caches are built per release because they bake in absolute paths of that release. Never copy `bootstrap/cache` between releases.

**Files the scripts create and delete on the server.** Create: `releases/<id>/`, `incoming/<archive>` and its `.sha256`, `backups/pre-migrate-*.sql.gz` (the `.partial` is renamed or removed), `current.next` (renamed over `current`), `.deploy.lock/`, `shared/storage` and the two symlinks on the first run, and a private temporary `dbcnf.*` file in `$TMPDIR`. Delete: this run's `incoming/<archive>` and `.sha256`, `releases/<id>` of a **failed** run (only when `current` does not point to it), releases beyond `KEEP_RELEASES` (never `current` or its predecessor), the lock and the temporary file. **Backups are never deleted by any script.**

### 6.3 Smoke checks

Replace `<app-host>`. Do them after every release; the first three also run from the terminal.

| What | How | Expect |
| --- | --- | --- |
| Health | `curl -s -o /dev/null -w '%{http_code}\n' https://<app-host>/up` | `200` |
| Security headers | `curl -sI https://<app-host>/login \| grep -iE '^(content-security-policy\|cache-control\|x-frame-options\|x-content-type-options\|strict-transport-security\|referrer-policy)'` | A CSP with `script-src 'self' 'nonce-...'` and no `unsafe-inline`; `Cache-Control: no-store, private`; `X-Frame-Options: DENY`; `X-Content-Type-Options: nosniff`; `Strict-Transport-Security: max-age=31536000` |
| Hidden files | `curl -s -o /dev/null -w '%{http_code}\n' https://<app-host>/.env` | `404` (or `403`), never `200` |
| Static assets | Open `https://<app-host>/login` in a browser | Styled page; the console shows no "Refused to ..." CSP message |
| Anonymous | `https://<app-host>/` | Redirects to `/login` |
| Sign in | "Iniciar sesión con Microsoft" as the admin | Lands on the tracker (`/`) with the KPI strip |
| Admin area | `https://<app-host>/admin`, then `/admin/envios` | The admin sees both; `/admin/envios` shows the effective mail configuration |
| Everyone else | The same URL as a Gerencia, Responsable or Lector user | The Spanish 403 page |
| Scheduler | `$PHP artisan schedule:list` on the server, then wait two minutes | The jobs are listed; with inbound on, `/admin/respuestas` shows a recent "Última ejecución del lector" |

The CSP was verified by tests on headers and markup only, not by a browser enforcing it ([README](../README.md#security-headers-and-the-content-security-policy)): the console check above is the first real test.

### 6.4 Doing it by hand (when the script cannot be used)

Same order as the table, from `~/<app-folder>` on the server, with `PHP=/usr/local/bin/ea-php83` and `ID=<release id>`:

```sh
mkdir releases/$ID && tar -xzf incoming/<archive>.tar.gz -C releases/$ID
(cd releases/$ID && sha256sum --check --quiet MANIFEST.sha256)
rm -rf releases/$ID/storage && ln -sfn ../../shared/storage releases/$ID/storage && ln -sfn ../../shared/.env releases/$ID/.env
cd releases/$ID && "$PHP" artisan down --retry=60
# back up: mysqldump with a private option file (chmod 600) holding the credentials; the password never goes on a command line
"$PHP" artisan migrate --force
"$PHP" artisan config:cache && "$PHP" artisan route:cache && "$PHP" artisan view:cache && "$PHP" artisan event:cache
"$PHP" artisan app:preflight || echo "STOP: do not switch"
cd ~/<app-folder> && ln -sfn releases/$ID current.next && mv -T current.next current
"$PHP" current/artisan up && "$PHP" current/artisan queue:restart
```

## 7. Cron lines for cPanel

cPanel » Cron Jobs » add **both** lines, every minute (`* * * * *`). Running the command once in a terminal does not schedule it.

```cron
* * * * * cd /home/<cpanel-user>/<app-folder>/current && /usr/local/bin/ea-php83 artisan schedule:run >> /home/<cpanel-user>/<app-folder>/shared/storage/logs/cron.log 2>&1
* * * * * cd /home/<cpanel-user>/<app-folder>/current && /usr/local/bin/ea-php83 artisan queue:work --stop-when-empty --max-time=50 >> /home/<cpanel-user>/<app-folder>/shared/storage/logs/cron.log 2>&1
```

- The output goes to a log, **not to `/dev/null`**: a wrong path or PHP binary then shows up there as "Could not open input file" or "command not found" instead of failing silently. `schedule:run` writes one short line per minute, about 90 KB a day; truncate the file now and then (`: > shared/storage/logs/cron.log`), or switch the redirect to `/dev/null` once everything is proven.
- `schedule:run` starts the digest, the five-minute outbox flush and the minute-by-minute reply poller. `queue:work --stop-when-empty --max-time=50` sends the queued e-mails and exits before the next minute starts (shared hosting has no long-running worker). Both go through `current`, so a switch takes effect on the next run.
- The README shows the same two lines ([Commands and cron](../README.md#commands-and-cron)); if one changes, change the other (a test compares them).
- Verify: `crontab -l` shows both lines; after two minutes `tail shared/storage/logs/cron.log` shows no error, `$PHP artisan schedule:list` lists the jobs and the outbox drains.

### 7.1 The PHP binary

**To verify on your host.** `ea-php83` is the EasyApache 4 pattern on cPanel (`/usr/local/bin/ea-php83`); some hosts use `/usr/local/bin/php` or `/opt/cpanel/ea-php83/root/usr/bin/php`, and a plain `php` may be an older version. Find yours, and use the **same** binary in `deploy.conf` (`PHP_BIN`) and in both cron lines:

```sh
ls /usr/local/bin | grep -i php
/usr/local/bin/ea-php83 -v          # must print PHP 8.3.x
```

Look at how the host's other cron jobs call PHP (Cron Jobs page) and copy that pattern.

## 8. Rollback

### 8.1 The code: one command

```sh
bash scripts/release/rollback.sh              # dry run: shows the plan
bash scripts/release/rollback.sh --execute    # current -> the release just before it, then artisan up
bash scripts/release/rollback.sh --execute --to 20261104T010203Z-aaaaaaaaaaaa    # a named release
```

It takes the same server lock as a deploy, checks that the target release is complete, flips `current` atomically, lifts maintenance mode, restarts the queue and health-checks. It keeps the target's own caches (built when it was deployed). If `shared/.env` changed since, run `$PHP artisan config:cache` in `current` afterwards. Releases are kept as described in [6.2](#62-what-deploysh---execute-does-in-order): the `KEEP_RELEASES` newest, plus `current` and the one before it, so a second rollback still has somewhere to go.

### 8.2 What is NOT reverted: the database

Migrations run once and stay. The previous code may not work with the new schema, or may work fine with the extra columns.

| Situation | Do |
| --- | --- |
| The migration only added tables or columns and the old code ignores them | Roll the code back; the schema can stay. Fix forward in the next release (preferred). Example: `app_corrections` (corrections as separate items) copies the old text of `apps.pending_corrections` and leaves that column untouched, so the previous release still runs; corrections added after the deploy are simply not visible to it. Same for `app_modules` (the module catalog): a new table and a foreign key on `app_corrections.module_id`, ignored by the previous release. Same for the `kind` and `assignee_name` columns of `app_corrections` (a kind that defaults to a correction and a responsible by name; the previous release ignores them). Same for `people` (the catalog of responsibles): a new table that only seeds names (it reads `apps.owner_name` and changes nothing in `apps`); the previous release keeps its free-text field and saves any name |
| The migration changed or dropped something the old code needs, or the data is damaged | Restore the dump taken before `migrate` ([8.3](#83-a-failed-or-bad-release-by-situation), case C), then put the old code back |

### 8.3 A failed or bad release, by situation

Find which of these you are in, then follow only that case.

**Case A. The deploy failed at `migrate` (before the switch).**
`current` still points at the good previous release. The script left the site in maintenance mode, removed the unused new release folder (it checks that `current` does not point to it) and printed the `up` command and the backup path. **Do not run `rollback.sh`**: nothing was switched, so it would move `current` one release too far back.

1. `cd ~/<app-folder>/current && $PHP artisan migrate:status` (the old code reads the schema as it is now).
2. If the schema is intact, or only additive changes that the old code ignores, lift maintenance: `cd ~/<app-folder>/current && $PHP artisan up`. The site serves the previous release. Fix the migration, build and deploy again.
3. If the schema is damaged, restore the dump first (case C), then run the same `up` command.
4. On a **first install** there is no `current`: fix the problem and run the deploy again; its `down` and `up` handle the maintenance file.

**Case B. The deploy finished and switched, and the new release turns out to be broken.**
`bash scripts/release/rollback.sh --execute` (8.1). It points `current` at the previous release and lifts maintenance mode. Then decide about the database with the table in 8.2: if the migration was additive, you are done; if not, restore (case C) **before** or right after the code goes back, with the site in maintenance mode (`$PHP artisan down --retry=60` from `current`, `up` when finished).

**Case C. The schema or the data is damaged: restore the dump.**
Restoring a dump only drops and recreates the tables that are **in the dump**. Tables that the new migrations created are not in it, so they survive, and the next `migrate` would stop with "table already exists". So restore into an **emptied** database:

```sh
ssh <ssh-alias>
cd ~/<app-folder>
$PHP current/artisan down --retry=60                       # skip if it is already down
ls -1 backups/ | tail                                      # pick the dump taken before THIS migrate
gzip -t backups/pre-migrate-<release id>-<time>-<random>.sql.gz && echo "dump is readable"   # stop here if it is not
$PHP current/artisan db:wipe --force                       # drops EVERY table, including the new ones and the audit triggers
gzip -dc backups/pre-migrate-<release id>-<time>-<random>.sql.gz | mysql -u <db-user> -p <db-name>   # type the password when asked
$PHP current/artisan migrate:status                        # must list only migrations the previous release knows
```

Alternative to `db:wipe`: in cPanel » phpMyAdmin select all tables of the database and drop them, or delete and recreate the database and its privileges under MySQL Databases. Everything written since the dump (comments, edits, audit entries, outbox rows) is lost, and e-mails already sent are not recalled. The dump holds the table definitions and the audit-log triggers (`--triggers`, default `--add-drop-table`). The password is typed at the prompt, never on the command line. When the restore is done, lift maintenance (`$PHP current/artisan up`) in case A, or run `rollback.sh` in case B. The next release's `migrate` then runs forward again on a consistent database.

## 9. Backups and retention

- **Before every migrate** the deploy writes `backups/pre-migrate-<release id>-<HHMMSS>-<random>.sql.gz` (chmod 600). The name is new on every run, the dump is created exclusively as `<name>.partial`, checked with `gzip -t` and only then renamed, so a retry after a half-failed migrate can never overwrite or delete the clean dump of the first attempt. **No script ever deletes a finished backup.** The only backup file a script removes is the `.partial` of its own failed run. Keep the last ten yourself: `ls -1t backups/pre-migrate-*.sql.gz | tail -n +11 | xargs -r rm --`.
- **`incoming/`** holds the uploaded archive only until the deploy has succeeded (step 18); a failed deploy leaves it there. Remove old ones: `find ~/<app-folder>/incoming -type f -mtime +14 -delete`.
- **Nightly backup (advice, not set up by the scripts).** Use cPanel Backup/Backup Wizard for the account, or a cron job that dumps with a private option file you create once by hand (`~/.tracker-backup.cnf`, `chmod 600`, with `[client]` user and password): `mysqldump --defaults-extra-file=$HOME/.tracker-backup.cnf --single-transaction --routines --triggers <db-name> | gzip -c > ~/<app-folder>/backups/nightly-$(date +\%F).sql.gz`. Copy the files off the server regularly (cPanel backups on the same account are not a disaster plan).
- **The audit log is append-only and must be in every backup.** It lives in the same database (`audit_log`), so a full dump covers it. Restoring replaces it with the dump's content; never edit it by hand, and do not try to "fix" audit rows with SQL (the triggers refuse, when they exist).
- Also keep, in a password manager and apart from the dumps: `shared/.env` (all the secrets) and the `APP_KEY`.
- `shared/storage` holds logs, file-based cache/session data and **the pictures people attach to corrections** (`shared/storage/app/private/corrections/<app id>/<random>.png|jpg|webp`, private, never under `public_html`; they survive every release because `storage` is linked from `shared/`). **`backup.sh` and the pre-migrate dump cover the database only, so these files are NOT in any backup the scripts make.** A restored database would point at pictures that exist only if the folder is restored too. Until the project decides on a backup for them, copy the folder off the server now and then: `tar -czf ~/pictures-$(date +%F).tar.gz -C ~/<app-folder>/shared/storage/app/private corrections`. Deleting a whole app by SQL leaves its folder behind (the app has no screen for that); remove `corrections/<app id>` by hand if you ever do.
- **PHP upload limits for the pictures.** A picture is up to 5 MB, so `upload_max_filesize` and `post_max_size` must both be at least `6M`. Check them with `$PHP -r 'echo ini_get("upload_max_filesize"), " ", ini_get("post_max_size"), PHP_EOL;'` or read the `upload_limits` line of `$PHP artisan app:preflight` (a WARN, never a FAIL: the rest of the app works without pictures). Many hosts ship `2M`: raise both in cPanel » MultiPHP INI Editor for the domain (**to verify** on this host, the CLI value can differ from the one the web server uses; the line the app trusts is the one shown by a real upload of a 5 MB picture). Until they are raised, bigger pictures are refused with a Spanish message.

## 10. Troubleshooting

| Symptom | Likely cause | What to do |
| --- | --- | --- |
| 500 right after a deploy | `.env` missing/wrong, unreadable, or the release was switched without the link | `tail -50 shared/storage/logs/laravel*.log`; check `ls -l releases/<id>/.env` is a symlink to `shared/.env`; run `$PHP artisan app:preflight` |
| The page shows old behaviour after a switch | PHP realpath cache or OPcache still resolves the old release | Wait about two minutes; if it persists ask the host about `opcache` revalidation or restart PHP from MultiPHP |
| **I changed `.env` and nothing happens** | `config:cache` froze the old values | `cd ~/<app-folder>/current && $PHP artisan config:cache` (and `$PHP artisan queue:restart`) |
| "Failed opening required .../vendor/autoload.php" | Archive built with `--skip-composer`, or an incomplete upload | Build again without `--skip-composer`; check `RELEASE_INFO` and `MANIFEST.sha256` |
| Permission denied writing logs, views, cache | `shared/storage` or `bootstrap/cache` not writable by the PHP user | `chmod -R u+rwX ~/<app-folder>/shared/storage ~/<app-folder>/releases/<id>/bootstrap/cache`; the PHP user is your cPanel account on most hosts (**to verify**) |
| Styles missing, plain page | `public/build` not in the archive, or the Document Root is not `current/public` | `ls releases/<id>/public/build/manifest.json`; check Domains » Document Root |
| `mv: cannot overwrite directory 'current'` | A real folder named `current` exists (cPanel made it) | Point the Document Root elsewhere, `rmdir` the empty folder, run the deploy again |
| Site stuck on the maintenance page | The deploy died after `down` and could not lift it | `$PHP artisan up` in `current` (or in the release it was running) |
| E-mails stay `pending` | The queue cron line is missing, or `GRAPH_MAIL_ENABLED` is not `true` | `crontab -l`; `/admin/envios`; `$PHP artisan mail:flush-outbox` after fixing |
| Graph 401 / `invalid_client` | Wrong or expired `GRAPH_CLIENT_SECRET` | Rows are held (not failed) for 6 hours; fix `.env`, `config:cache`, the backlog goes out |
| Graph 403 / `ErrorAccessDenied` | Application Access Policy missing or not propagated yet | Wait, then reset the failed rows ([README](../README.md#outbox-lifecycle)); check the policy covers the mailbox for `Mail.Send` and `Mail.Read` |
| The digest arrives at the wrong hour | The scheduler decides in America/Bogota, whatever the server clock says | Set `DIGEST_TIME` or use `/admin/envios`; the server timezone does not matter |
| Everyone shares one login throttle bucket | Behind a proxy that is not trusted | `TRUSTED_PROXIES` ([README](../README.md#static-files-dotfiles-and-proxies)); leave empty on plain cPanel |
| Preflight FAIL `cache_store` or `session_driver` | `CACHE_STORE`/`SESSION_DRIVER` is `array`/`null`, or the `cache`/`sessions` tables are missing | Set `database` in `.env`, `config:cache`, check `$PHP artisan migrate:status` |
| Preflight WARN `audit_trigger` | The database user lacks `TRIGGER` (or binary logging forbids it) | Accepted by design; ask the host for the privilege and retry as described in the README |
| Queue never runs | Cron path or PHP binary wrong | Run the cron command by hand from a terminal and read the output; compare with the host's other cron jobs |
| `ssh` asks for a password or hangs | Key not authorized, wrong alias, SSH disabled | `ssh -v <ssh-alias>`; SSH Access in cPanel |
| "another deploy or rollback holds .../.deploy.lock" | A deploy is running, or an earlier run was killed before it released the lock | Look at `cat ~/<app-folder>/.deploy.lock/holder`. If no deploy is running: `rm -rf -- ~/<app-folder>/.deploy.lock` |
| "--first-install refused: .../current already exists" | The server already has a `current`, so this is not a first install | Deploy without `--first-install` |
| A complete `releases/<id>` that nobody uses (the connection dropped during extract or right after) | The remote cleanup could not run | `readlink ~/<app-folder>/current`: if it points elsewhere, `rm -rf -- ~/<app-folder>/releases/<id>`; if it points to that folder, it is live, keep it |
| After a failed deploy `current` is not what you expected | The connection broke around the switch | `readlink ~/<app-folder>/current` is the truth. Point it where you want with `rollback.sh --execute --to <id>` |
| `incoming/` fills up the quota | Failed deploys leave their archive | `find ~/<app-folder>/incoming -type f -mtime +14 -delete` |

## 11. Security notes

- **The `.env` is outside the Document Root** (`shared/.env`, two levels above `public/`), `chmod 600`, owned by the account. `public/.htaccess` also refuses dotfiles as a second lock.
- **Permissions.** Folders 755, files 644 (the deploy normalises each release), `shared/.env` 600, `backups/` 700 and its files 600. Nothing is world-writable.
- **Never commit secrets.** `.env`, `deploy.conf` and `dist/` are git-ignored; the archive never contains an `.env*` file; the scripts accept no secret as an argument and print none.
- **SSH: keys only.** The scripts use `BatchMode=yes` and never prompt. Protect the private key with a passphrase and an agent. Do not enable password SSH on the account if the host lets you disable it.
- **Rotating `GRAPH_CLIENT_SECRET`** (same for `MICROSOFT_CLIENT_SECRET`): create the new secret in Entra beside the old one, edit `shared/.env`, `$PHP artisan config:cache` and `$PHP artisan queue:restart` in `current`, send one test (an outbox row ends `sent`), then delete the old secret in Entra. A cached access token keeps working until it expires.
- **Maintenance windows.** `down` makes visitors see the Spanish 503 page until `up`; schedule releases accordingly. Preflight and the caches run while the site is down.
- **HSTS.** Switch on https for the whole host before the first visit; do not turn off HTTPS later without waiting for the max-age to run out.

## 12. When something is unexpected

Stop, do not improvise on the server. Keep the output, run `$PHP artisan app:preflight`, read the log, and if the site is down for users, use [section 8](#8-rollback) first and investigate afterwards. Code changes go through a new build; do not edit files inside `releases/`.

## 13. What was verified, and what was not

**Continuous integration** (`.github/workflows/ci.yml`) runs on every pull request and every push to `main`, in two jobs. `quality` runs Pint, the whole suite on SQLite without the PHPUnit group `mysql`, and the front-end build. `mysql` starts a throwaway MariaDB 10.11, runs `php artisan migrate --force` on the empty database and then the group `mysql` (`tests/Feature/Database/MariaDbSchemaTest.php`: the key tables and indexes, and the `audit_log` triggers refusing an UPDATE and a DELETE). While both jobs are green, the row below about `migrate --force` on an empty MariaDB holds for the migrations and the triggers as the database root user; the host's `TRIGGER` privilege is still not verified.

| Item | Status | How |
| --- | --- | --- |
| Scripts parse (`bash -n`) and have `--help` | Verified | Tests in `tests/Feature/Release` |
| Dry run prints every step in order and runs nothing; `ssh`, `scp`, `rsync` and `curl` never called | Verified | Tests with stubs that fail the test if called |
| `--execute` refuses missing config, placeholders, unsafe values, a missing or corrupt archive | Verified | Tests; the stubs record zero calls |
| Order of the `--execute` calls; abort before the switch on a failing preflight; maintenance lifted on a failure before `migrate` and left on when `migrate` fails; no cleanup once the switch was attempted | Verified against stubs | Tests with a stub `ssh` |
| The scripts that run on the server (`scripts/release/remote/*.sh`): backup never overwrites or deletes a finished dump, cleanup never removes the live release, prune keeps the right releases, the rollback target is the release before `current`, strict preflight parsing, the lock | Verified locally | Run by tests against a temporary directory tree with shims for `php`, `mysqldump` and `readlink` (Git Bash on Windows cannot make real symlinks). **Not** run on a real server, and not with real symlinks, MariaDB or a real `app:preflight` |
| Newest archive chosen by UTC stamp; `--execute` needs `--archive`; dirty archives need a flag | Verified | Tests with several archives |
| Archive contents and exclusions, `MANIFEST.sha256`, `RELEASE_INFO`, working tree untouched | Verified | Fixture repository in tests, plus one real local build (composer `--no-dev`, 5.6 MB, no dev packages, no `.env*`) |
| Every `$PHP artisan` command and `.env` key named in this document exists | Verified | `ReleaseDocumentationTest` |
| `npm ci` / `npm run build` inside the temporary copy | **Not verified** | Skipped (`--skip-npm`) in the local build; the repository's own `npm run build` is the same command |
| SSH, `scp`, host key, jailed shell, `bash`, `tar`, `sha256sum`, `mv -T`, `ln -sfn` on the host | **Not verified** | Needs the real server |
| Symlinked Document Root accepted by cPanel and followed by Apache; realpath cache behaviour | **Not verified** | Needs the real server |
| `mysqldump` options, `--defaults-extra-file`, reading credentials through the app on MariaDB 10.11 | **Not verified** | Needs MariaDB |
| `migrate --force` on an empty MariaDB; the audit trigger migration and the `TRIGGER` privilege | **Not verified** | SQLite in tests only |
| PHP binary path, extensions list, cron lines, `queue:work --max-time=50` | **Not verified** | Needs the host |
| CSP and headers in a real browser; HSTS | **Not verified** | Headers are tested, enforcement is not |
| Graph mail and inbound, Entra, Application Access Policy | **Not verified** | README "Before enabling in production" |
