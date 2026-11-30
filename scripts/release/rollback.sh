#!/usr/bin/env bash
#
# Point `current` back at the previous release (or at one you name) and lift maintenance mode.
#
# DRY RUN BY DEFAULT: without --execute this script only prints the commands it would run and never calls ssh.
#
# Usage:
#   bash scripts/release/rollback.sh [options]
#
# Options:
#   --execute      Really run the steps (ssh, key authentication only). Requires a complete configuration.
#   --dry-run      Explicit form of the default.
#   --to ID        Release to activate (a folder name under releases/, for example 20261105T120000Z-0123456789ab).
#                  Default: the release just before the current one.
#   --config FILE  Configuration file (default: scripts/release/deploy.conf, or $DEPLOY_CONF).
#   -h, --help     Show this help.
#
# Uses the same configuration as deploy.sh (SSH_TARGET, REMOTE_BASE, PHP_BIN, KEEP_RELEASES, HEALTH_URL).
#
# What this does NOT do: it does not undo database migrations. A release that ran migrations may not work with the
# older code, or the older code may not need the new columns. Decide between a forward fix and restoring the dump taken
# before migrate (backups/pre-migrate-<release>-<time>-<random>.sql.gz on the server): docs/DEPLOY.md, section 8.
# The caches (config, route, view, event) of the target release were built when it was deployed and are used as they
# are; if shared/.env changed since, run config:cache in the current release afterwards.

set -euo pipefail

SCRIPT_NAME="rollback"
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/release/common.sh
. "$SCRIPT_DIR/common.sh"

usage() {
    sed -n '2,/^$/p' "${BASH_SOURCE[0]}" | sed -e '/^$/d' -e 's/^# \{0,1\}//'
}

EXECUTE=0
EXPLICIT_DRY=0
TARGET_ID=""
TO_GIVEN=0
CONFIG_FILE="${DEPLOY_CONF:-$SCRIPT_DIR/deploy.conf}"
CONFIG_GIVEN=0

while [ $# -gt 0 ]; do
    case "$1" in
        --execute) EXECUTE=1 ;;
        --dry-run) EXPLICIT_DRY=1 ;;
        --to)
            [ $# -ge 2 ] || die "--to needs a release id"
            TARGET_ID="$2"
            TO_GIVEN=1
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
if [ "$TO_GIVEN" -eq 1 ] && ! [[ "$TARGET_ID" =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{7,40}(-dirty)?$ ]]; then
    die "--to must be a release folder name like 20261105T120000Z-0123456789ab"
fi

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

if [ "${#CONFIG_ERRORS[@]}" -gt 0 ] && [ "$EXECUTE" -eq 1 ]; then
    printf 'rollback: refusing to run with --execute:\n' >&2
    report_config_errors || true
    printf 'Nothing was run. Fix the configuration (see scripts/release/deploy.conf.example) and try again.\n' >&2
    exit 2
fi

BASE="${REMOTE_BASE:-<REMOTE_BASE>}"
PHP="${PHP_BIN:-<PHP_BIN>}"
HOST="${SSH_TARGET:-<SSH_TARGET>}"
[ -n "${HEALTH_URL:-}" ] || HEALTH_URL="<HEALTH_URL>"
SSH_TARGET="$HOST"
PHP_BIN="$PHP"
LOCK_HOLDER="rollback-$(date -u +%Y%m%dT%H%M%SZ)"
LOCK_HELD=0
TOTAL=8
N=0

step() {
    N=$((N + 1))
    printf '\n[%d/%d] %s\n' "$N" "$TOTAL" "$1"
}

on_exit() {
    local rc=$?
    trap - EXIT
    set +e
    if [ "$EXECUTE" -eq 1 ] && [ "$LOCK_HELD" -eq 1 ]; then
        if ! remote_script_quiet lock release "$BASE" "$LOCK_HOLDER" >&2; then
            printf 'Could not release the lock. If no deploy or rollback is running, remove it:\n' >&2
            show_ssh "rm -rf -- $(printf '%q' "$BASE/.deploy.lock")" >&2
        fi
    fi
    exit "$rc"
}
trap on_exit EXIT

if [ "$EXECUTE" -eq 1 ]; then
    printf 'EXECUTING rollback on %s (base %s)\n' "$HOST" "$BASE"
else
    printf 'DRY RUN: nothing below is executed. Pass --execute to run these steps.\n'
    printf 'Target %s, base %s\n' "$HOST" "$BASE"
    if [ "${#CONFIG_ERRORS[@]}" -gt 0 ]; then
        printf '\nNOTE: --execute would refuse to start because:\n'
        for p in "${CONFIG_ERRORS[@]}"; do
            printf '  - %s\n' "$p"
        done
    fi
fi

# 1 ------------------------------------------------------------------------------------------------------------------
step "Take the server lock (one deploy or rollback at a time)"
remote_script_file lock acquire "$BASE" "$LOCK_HOLDER"
LOCK_HELD=1

# 2 ------------------------------------------------------------------------------------------------------------------
step "Pick the release to activate (the one before current, or --to) and check it is complete"
RESOLVED="PREVIOUS_RELEASE"
if [ "$EXECUTE" -eq 1 ]; then
    show_ssh "bash -s -- $(quote "$BASE") $(quote "$TARGET_ID")"
    show_body "$(cat -- "$SCRIPT_DIR/remote/resolve.sh")"
    RESOLVED="$(remote_script_quiet resolve "$BASE" "$TARGET_ID" | tail -n 1)"
    if ! [[ "$RESOLVED" =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{7,40}(-dirty)?$ ]]; then
        die "the server did not return a release id"
    fi
    printf '    rolling back to %s\n' "$RESOLVED"
else
    remote_script_file resolve "$BASE" "$TARGET_ID"
    if [ -n "$TARGET_ID" ]; then RESOLVED="$TARGET_ID"; fi
fi

# 3 ------------------------------------------------------------------------------------------------------------------
step "Switch the current symlink atomically (ln -sfn + mv -T)"
remote_command "$(switch_string "$BASE" "$RESOLVED")"

# 4 ------------------------------------------------------------------------------------------------------------------
step "Maintenance mode off"
remote_command "$(artisan_string "$BASE/current" up)"

# 5 ------------------------------------------------------------------------------------------------------------------
step "Ask queue workers to restart (best effort)"
if [ "$EXECUTE" -eq 1 ]; then
    remote_command "$(artisan_string "$BASE/current" queue:restart)" || printf '    queue:restart failed; harmless with queue:work --stop-when-empty\n'
else
    remote_command "$(artisan_string "$BASE/current" queue:restart)"
fi

# 6 ------------------------------------------------------------------------------------------------------------------
step "Health check (waits for PHP caches first; proves the app answers, not which release)"
if ! health_check; then
    printf '\nrollback: the health check did NOT pass after the switch. Check storage/logs on the server.\n' >&2
    exit 1
fi

# 7 ------------------------------------------------------------------------------------------------------------------
step "Release the server lock"
remote_script_file lock release "$BASE" "$LOCK_HOLDER"
LOCK_HELD=0

# 8 ------------------------------------------------------------------------------------------------------------------
step "Reminder"
printf '    The database was NOT changed. If the release you left ran migrations, decide between a forward fix\n'
printf '    and restoring a backups/pre-migrate-<release>-<time>-<random>.sql.gz (docs/DEPLOY.md, section 8).\n'
if [ "$EXECUTE" -ne 1 ]; then
    printf '\nDRY RUN COMPLETE: no remote command ran.\n'
fi
