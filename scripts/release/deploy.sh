#!/usr/bin/env bash
#
# Upload a built release archive to the cPanel server over SSH and switch the `current` symlink to it.
#
# DRY RUN BY DEFAULT: without --execute this script only prints, in order, every command it would run, with the host and
# paths filled in. It never calls ssh, scp or rsync in that mode. The one local thing it does in both modes is to verify
# the archive against its .sha256 file.
#
# Usage:
#   bash scripts/release/deploy.sh [options]
#
# Options:
#   --execute            Really run the steps (ssh and scp, key authentication only). Requires a complete configuration
#                        and an explicit --archive.
#   --dry-run            Explicit form of the default.
#   --archive FILE       Archive to deploy. REQUIRED with --execute (an archive is never picked silently for a real run).
#                        A dry run without it shows the newest by the UTC stamp in the file name. Needs FILE.sha256 beside it.
#   --allow-dirty-archive  Needed to deploy an archive built with --allow-dirty (its name contains -dirty-).
#   --config FILE        Configuration file (default: scripts/release/deploy.conf, or $DEPLOY_CONF).
#   --first-install      First deployment into an EMPTY database, only while no `current` exists on the server. The
#                        pre-switch app:preflight may still report company_tenant and admin_signin as FAIL (tenants and
#                        the admin cannot exist before the first migrate); any other FAIL, or a crash, still aborts. The
#                        health check is skipped, because the cPanel Document Root can only point at current/public once
#                        the first switch has created it.
#   --skip-backup        Do not take the mysqldump before migrate. Discouraged: only when the server has no mysqldump
#                        and you took a backup another way.
#   -h, --help           Show this help.
#
# Configuration (untracked file scripts/release/deploy.conf with KEY=VALUE lines, or the same names as environment
# variables; the environment wins). See deploy.conf.example.
#   SSH_TARGET     ssh alias (from ~/.ssh/config) or [user@]host
#   REMOTE_BASE    application folder on the server (absolute, or relative to the home directory); not inside public_html
#   PHP_BIN        PHP 8.3 binary on the server, for example /usr/local/bin/ea-php83 (verify it on your host)
#   KEEP_RELEASES  how many releases to keep (2 to 50)
#   HEALTH_URL     https URL that must answer 200 after the switch, for example https://<host>/up
# A missing value, a value that still looks like a placeholder, or an unsafe value makes --execute refuse to start.
#
# Steps, in order: verify the archive -> take the server lock -> remote checks -> upload -> verify on the server -> extract
# and check the MANIFEST -> link shared .env and storage -> maintenance mode on -> mysqldump -> migrate --force -> config,
# route, view and event caches -> app:preflight (a failure aborts BEFORE the switch) -> atomic symlink switch ->
# maintenance mode off -> confirm current on the server -> queue:restart -> wait and health check -> prune old releases
# -> release the lock.
#
# If a step fails: before migrate, or after migrate succeeded, maintenance mode is lifted again. If migrate ITSELF fails
# the site is left in maintenance mode on purpose (the schema may be half migrated and the old code must not run on it);
# the script prints the exact command to lift it and the backup to restore. A release folder left by a failed deploy is
# removed only when `current` provably does not point to it. It prints the rollback command at the end.

set -euo pipefail

SCRIPT_NAME="deploy"
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd -- "$SCRIPT_DIR/../.." && pwd)"
# shellcheck source=scripts/release/common.sh
. "$SCRIPT_DIR/common.sh"

usage() {
    sed -n '2,/^$/p' "${BASH_SOURCE[0]}" | sed -e '/^$/d' -e 's/^# \{0,1\}//'
}

EXECUTE=0
EXPLICIT_DRY=0
FIRST_INSTALL=0
SKIP_BACKUP=0
ALLOW_DIRTY_ARCHIVE=0
CONFIG_FILE="${DEPLOY_CONF:-$SCRIPT_DIR/deploy.conf}"
CONFIG_GIVEN=0
ARCHIVE_ARG=""
DIST_DIR="${DEPLOY_DIST_DIR:-$REPO_ROOT/dist}"

while [ $# -gt 0 ]; do
    case "$1" in
        --execute) EXECUTE=1 ;;
        --dry-run) EXPLICIT_DRY=1 ;;
        --first-install) FIRST_INSTALL=1 ;;
        --skip-backup) SKIP_BACKUP=1 ;;
        --allow-dirty-archive) ALLOW_DIRTY_ARCHIVE=1 ;;
        --archive)
            [ $# -ge 2 ] || die "--archive needs a file"
            ARCHIVE_ARG="$2"
            shift
            ;;
        --config)
            [ $# -ge 2 ] || die "--config needs a file"
            CONFIG_FILE="$2"
            CONFIG_GIVEN=1
            shift
            ;;
        -h | --help)
            usage
            exit 0
            ;;
        *) die "unknown option: $1 (see --help)" ;;
    esac
    shift
done

if [ "$EXECUTE" -eq 1 ] && [ "$EXPLICIT_DRY" -eq 1 ]; then
    die "--execute and --dry-run contradict each other"
fi
if [ "$SKIP_BACKUP" -eq 1 ] && [ "$EXECUTE" -ne 1 ]; then
    printf 'note: --skip-backup only matters with --execute\n' >&2
fi

# --- configuration and archive ---------------------------------------------------------------------------------------

SSH_TARGET="${SSH_TARGET:-}"
REMOTE_BASE="${REMOTE_BASE:-}"
PHP_BIN="${PHP_BIN:-}"
KEEP_RELEASES="${KEEP_RELEASES:-}"
HEALTH_URL="${HEALTH_URL:-}"

if [ -f "$CONFIG_FILE" ]; then
    load_config "$CONFIG_FILE"
elif [ "$CONFIG_GIVEN" -eq 1 ]; then
    die "configuration file not found: $CONFIG_FILE"
fi
validate_config

PROBLEMS=("${CONFIG_ERRORS[@]}")

ARCHIVE_GIVEN=1
if [ -z "$ARCHIVE_ARG" ]; then
    ARCHIVE_GIVEN=0
    ARCHIVE_ARG="$(newest_archive "$DIST_DIR")"
fi
ARCHIVE=""
CHECKSUM_OK=0
CHECKSUM_VALUE=""
if [ -z "$ARCHIVE_ARG" ] || [ ! -f "$ARCHIVE_ARG" ]; then
    PROBLEMS+=("no archive found (run scripts/release/build.sh, then pass --archive FILE)")
    ARCHIVE_NAME="tracker-apps-<gitsha>-<timestamp>.tar.gz"
    RELEASE_ID="<timestamp>-<gitsha>"
    ARCHIVE="dist/$ARCHIVE_NAME"
else
    ARCHIVE="$(absolute_path "$ARCHIVE_ARG")"
    if parse_archive_name "$ARCHIVE"; then
        :
    else
        PROBLEMS+=("the archive name must look like tracker-apps-<gitsha>-<UTC stamp>.tar.gz")
        ARCHIVE_NAME="$(basename -- "$ARCHIVE")"
        RELEASE_ID="<timestamp>-<gitsha>"
    fi
    if [ ! -f "$ARCHIVE.sha256" ]; then
        PROBLEMS+=("checksum file missing: $ARCHIVE.sha256")
    elif (cd -- "$(dirname -- "$ARCHIVE")" && sha256sum --check --status -- "$(basename -- "$ARCHIVE").sha256" >/dev/null 2>&1); then
        CHECKSUM_OK=1
        CHECKSUM_VALUE="$(cut -d' ' -f1 <"$ARCHIVE.sha256")"
    else
        PROBLEMS+=("the archive does not match its .sha256 file (corrupt or modified)")
    fi
    if [ "$ARCHIVE_GIVEN" -eq 0 ]; then
        PROBLEMS+=("--execute needs an explicit --archive FILE; the newest archive by its UTC stamp is $(basename -- "$ARCHIVE") (stamp $(archive_stamp "$ARCHIVE"), sha256 ${CHECKSUM_VALUE:-unknown}); rerun with: --archive $(printf '%q' "$ARCHIVE")")
    fi
    if [[ "$ARCHIVE_NAME" == *-dirty-* ]] && [ "$ALLOW_DIRTY_ARCHIVE" -ne 1 ]; then
        PROBLEMS+=("$ARCHIVE_NAME was built from a dirty tree; pass --allow-dirty-archive to deploy it anyway")
    fi
fi
if [ "$EXECUTE" -eq 1 ]; then
    if [ "${#PROBLEMS[@]}" -gt 0 ]; then
        printf 'deploy: refusing to run with --execute:\n' >&2
        for p in "${PROBLEMS[@]}"; do
            printf '  - %s\n' "$p" >&2
        done
        printf 'Nothing was run. Fix the configuration (see scripts/release/deploy.conf.example) and try again.\n' >&2
        exit 2
    fi
fi

# --- plan ------------------------------------------------------------------------------------------------------------

BASE="${REMOTE_BASE:-<REMOTE_BASE>}"
PHP="${PHP_BIN:-<PHP_BIN>}"
HOST="${SSH_TARGET:-<SSH_TARGET>}"
KEEP="${KEEP_RELEASES:-<KEEP_RELEASES>}"
[ -n "${HEALTH_URL:-}" ] || HEALTH_URL="<HEALTH_URL>"
SSH_TARGET="$HOST"
PHP_BIN="$PHP"
REL="$BASE/releases/$RELEASE_ID"
# Unique per run: release id, UTC time and a random part. A backup is never overwritten, and a retry never reuses a name.
BACKUP_NAME="pre-migrate-$RELEASE_ID-$(date -u +%H%M%S)-$RANDOM$RANDOM.sql.gz"
BACKUP_FILE="$BASE/backups/$BACKUP_NAME"
LOCK_HOLDER="deploy-$RELEASE_ID"
TOTAL=21
N=0

step() {
    N=$((N + 1))
    CURRENT_STEP="$1"
    printf '\n[%d/%d] %s\n' "$N" "$TOTAL" "$1"
}

# State read by the exit handler.
CURRENT_STEP="start"
MAINT_ON=0
RELEASE_CREATED=0
SWITCH_ATTEMPTED=0
SWITCHED=0
MIGRATING=0
LOCK_HELD=0

on_exit() {
    local rc=$?
    trap - EXIT
    set +e
    if [ "$EXECUTE" -eq 1 ] && [ "$rc" -ne 0 ]; then
        printf '\ndeploy FAILED (exit %s) during: %s\n' "$rc" "$CURRENT_STEP" >&2
        if [ "$MIGRATING" -eq 1 ]; then
            # migrate itself failed or was cut off: the schema may be half changed. Do NOT bring the old code back up.
            printf '\nThe site is STILL IN MAINTENANCE MODE, on purpose: migrate did not finish cleanly, so the old code must not run on a\n' >&2
            printf 'half-migrated schema. Look at php artisan migrate:status on the server, then choose (docs/DEPLOY.md, section 8):\n' >&2
            printf '  - forward fix: correct the migration, build and deploy again; or\n' >&2
            printf '  - restore the dump taken before migrate: %s (on the server).\n' "$BACKUP_FILE" >&2
            if [ "$FIRST_INSTALL" -eq 1 ]; then
                printf 'This was a first install: there is no `current` yet. Fix the problem and run the deploy again; it lifts maintenance mode itself.\n' >&2
            else
                printf 'When the database is in a state the previous release accepts, lift maintenance mode with:\n' >&2
                show_ssh "$(artisan_string "$BASE/current" up)" >&2
            fi
        elif [ "$MAINT_ON" -eq 1 ]; then
            printf 'lifting maintenance mode...\n' >&2
            if ssh "${SSH_OPTS[@]}" -- "$SSH_TARGET" "$(artisan_string "$REL" up)" </dev/null; then
                printf 'maintenance mode is off again.\n' >&2
            else
                printf 'COULD NOT lift maintenance mode. Run:\n' >&2
                show_ssh "$(artisan_string "$REL" up)" >&2
            fi
        fi
        if [ "$RELEASE_CREATED" -eq 1 ] && [ "$SWITCHED" -eq 0 ]; then
            if [ "$SWITCH_ATTEMPTED" -eq 1 ]; then
                # The switch may have happened even though the connection broke: never delete the release in that case.
                printf 'The switch may or may not have happened. %s was NOT removed. Check on the server: readlink %s/current\n' "$REL" "$BASE" >&2
                printf 'If it points to releases/%s the new release is live (roll back with rollback.sh --execute if it is bad).\n' "$RELEASE_ID" >&2
            elif remote_script_quiet cleanup "$BASE" "$RELEASE_ID" >&2; then
                :
            else
                printf 'Could not run the cleanup check. The folder %s may remain; check readlink %s/current before deleting it.\n' "$REL" "$BASE" >&2
            fi
        fi
        if [ "$SWITCHED" -eq 1 ]; then
            printf 'The new release IS live. To go back: bash scripts/release/rollback.sh --execute\n' >&2
        elif [ "$SWITCH_ATTEMPTED" -eq 0 ]; then
            printf '`current` was not switched: the site still serves the previous release (if there is one).\n' >&2
        fi
    fi
    if [ "$EXECUTE" -eq 1 ] && [ "$LOCK_HELD" -eq 1 ]; then
        if ! remote_script_quiet lock release "$BASE" "$LOCK_HOLDER" >&2; then
            printf 'Could not release the deploy lock. If no deploy is running, remove it:\n' >&2
            show_ssh "rm -rf -- $(printf '%q' "$BASE/.deploy.lock")" >&2
        fi
    fi
    exit "$rc"
}
trap on_exit EXIT

if [ "$EXECUTE" -eq 1 ]; then
    printf 'EXECUTING against %s (base %s), release %s\n' "$HOST" "$BASE" "$RELEASE_ID"
else
    printf 'DRY RUN: nothing below is executed. Pass --execute to run these steps.\n'
    printf 'Target %s, base %s, release %s\n' "$HOST" "$BASE" "$RELEASE_ID"
    if [ "${#PROBLEMS[@]}" -gt 0 ]; then
        printf '\nNOTE: --execute would refuse to start because:\n'
        for p in "${PROBLEMS[@]}"; do
            printf '  - %s\n' "$p"
        done
    fi
fi
printf 'Archive %s\n' "$ARCHIVE"
if [ "$ARCHIVE_GIVEN" -eq 0 ] && [ -n "$ARCHIVE_ARG" ] && [ -f "$ARCHIVE_ARG" ]; then
    printf '  (newest by UTC stamp %s; a real run needs --archive)\n' "$(archive_stamp "$ARCHIVE")"
fi
if [ "$FIRST_INSTALL" -eq 1 ]; then printf 'Mode: first install (empty database)\n'; fi
if [ "$SKIP_BACKUP" -eq 1 ]; then printf 'Mode: --skip-backup (no mysqldump before migrate)\n'; fi

# 1 ------------------------------------------------------------------------------------------------------------------
step "Verify the archive against its checksum (local, read only)"
show_command sha256sum --check -- "$(basename -- "$ARCHIVE").sha256"
if [ "$CHECKSUM_OK" -eq 1 ]; then
    printf '    checksum OK (sha256 %s)\n' "$CHECKSUM_VALUE"
else
    printf '    (not checked: see the note above)\n'
fi

# 2 ------------------------------------------------------------------------------------------------------------------
step "Take the server lock (one deploy or rollback at a time)"
remote_script_file lock acquire "$BASE" "$LOCK_HOLDER"
LOCK_HELD=1

# 3 ------------------------------------------------------------------------------------------------------------------
step "Check the server: folders, shared/.env, PHP version and extensions"
preflight_mode="strict"
if [ "$FIRST_INSTALL" -eq 1 ]; then preflight_mode="first-install"; fi
remote_script_file prepare "$BASE" "$PHP" "$preflight_mode"

# 4 ------------------------------------------------------------------------------------------------------------------
step "Upload the archive and its checksum to incoming/"
local_command scp "${SSH_OPTS[@]}" -- "$ARCHIVE" "$ARCHIVE.sha256" "$HOST:$BASE/incoming/"

# 5 ------------------------------------------------------------------------------------------------------------------
step "Verify the upload on the server"
remote_command "cd -- $(quote "$BASE/incoming") && sha256sum --check -- $(quote "$ARCHIVE_NAME.sha256")"

# 6 ------------------------------------------------------------------------------------------------------------------
step "Extract into releases/$RELEASE_ID and verify MANIFEST.sha256"
remote_script_file extract "$BASE" "$RELEASE_ID" "$ARCHIVE_NAME"
RELEASE_CREATED=1

# 7 ------------------------------------------------------------------------------------------------------------------
step "Link the shared .env and storage into the release"
remote_script_file link "$BASE" "$RELEASE_ID"

# 8 ------------------------------------------------------------------------------------------------------------------
step "Maintenance mode on"
MAINT_ON=1
remote_command "$(artisan_string "$REL" down --retry=60)"

# 9 ------------------------------------------------------------------------------------------------------------------
if [ "$SKIP_BACKUP" -eq 1 ]; then
    step "Database backup SKIPPED (--skip-backup)"
    printf '    no mysqldump will be taken before migrate\n'
else
    step "Back up the database with mysqldump (unique file name, never overwritten; credentials stay on the server)"
    remote_script_file backup "$BASE" "$RELEASE_ID" "$PHP" "$BACKUP_NAME"
fi

# 10 -----------------------------------------------------------------------------------------------------------------
step "Run the migrations (if this fails the site is left in maintenance mode on purpose)"
MIGRATING=1
remote_command "$(artisan_string "$REL" migrate --force)"
MIGRATING=0

# 11 -----------------------------------------------------------------------------------------------------------------
step "Build the caches (config, route, view, event) inside the release"
for cache in config:cache route:cache view:cache event:cache; do
    remote_command "$(artisan_string "$REL" "$cache")"
done

# 12 -----------------------------------------------------------------------------------------------------------------
step "Production preflight; a failure aborts BEFORE the switch"
remote_script_file preflight "$BASE" "$RELEASE_ID" "$PHP" "$preflight_mode"

# 13 -----------------------------------------------------------------------------------------------------------------
step "Switch the current symlink atomically (ln -sfn + mv -T)"
SWITCH_ATTEMPTED=1
remote_command "$(switch_string "$BASE" "$RELEASE_ID")"
SWITCHED=1

# 14 -----------------------------------------------------------------------------------------------------------------
step "Maintenance mode off"
remote_command "$(artisan_string "$BASE/current" up)"
MAINT_ON=0

# 15 -----------------------------------------------------------------------------------------------------------------
step "Confirm on the server that current is this release and that its CLI boots"
remote_command "cd -- $(quote "$BASE") && test \"\$(readlink current)\" = $(quote "releases/$RELEASE_ID") && grep -E '^(git_sha|git_branch|build_time_utc)=' current/RELEASE_INFO && $(quote "$PHP") current/artisan about --only=environment"

# 16 -----------------------------------------------------------------------------------------------------------------
step "Ask queue workers to restart (best effort)"
if [ "$EXECUTE" -eq 1 ]; then
    remote_command "$(artisan_string "$BASE/current" queue:restart)" || printf '    queue:restart failed; harmless with queue:work --stop-when-empty\n'
else
    remote_command "$(artisan_string "$BASE/current" queue:restart)"
fi

# 17 -----------------------------------------------------------------------------------------------------------------
step "Health check (waits for PHP caches first; proves the app answers, not which release)"
CURRENT_STEP="health check"
if [ "$FIRST_INSTALL" -eq 1 ]; then
    # The cPanel Document Root cannot point at current/public before the first switch has created it.
    printf '    Health check skipped (first install): set the Document Root to %s/current/public in cPanel, then open %s\n' "$BASE" "$HEALTH_URL"
elif ! health_check; then
    printf '\ndeploy: the health check did NOT pass. The new release is live.\n' >&2
    printf 'Look at storage/logs on the server, or go back: bash scripts/release/rollback.sh --execute\n' >&2
    exit 1
fi

# 18 -----------------------------------------------------------------------------------------------------------------
step "Prune old releases (keep $KEEP, plus current and its predecessor) and remove the uploaded archive"
remote_script_file prune "$BASE" "$KEEP" "$ARCHIVE_NAME"

# 19 -----------------------------------------------------------------------------------------------------------------
step "Release the server lock"
remote_script_file lock release "$BASE" "$LOCK_HOLDER"
LOCK_HELD=0

# 20 -----------------------------------------------------------------------------------------------------------------
step "Finished"
CURRENT_STEP="finished"
if [ "$EXECUTE" -eq 1 ]; then
    printf '    release %s is live. Run the smoke checks of docs/DEPLOY.md (section 6.3) to confirm it.\n' "$RELEASE_ID"
else
    printf '    (dry run: nothing was executed)\n'
fi

# 21 -----------------------------------------------------------------------------------------------------------------
step "Rollback command"
ROLLBACK="bash scripts/release/rollback.sh --execute"
if [ "$CONFIG_GIVEN" -eq 1 ]; then
    ROLLBACK+=" --config $(quote "$CONFIG_FILE")"
fi
printf '    %s      # flips `current` back to the previous release; it does NOT undo migrations\n' "$ROLLBACK"
printf '    database backup taken before migrate: %s (on the server; the scripts never delete it)\n' "$BACKUP_FILE"
if [ "$EXECUTE" -ne 1 ]; then
    printf '\nDRY RUN COMPLETE: no remote command ran.\n'
fi
