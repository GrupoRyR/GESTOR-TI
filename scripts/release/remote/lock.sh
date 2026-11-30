# Runs ON THE SERVER, sent on stdin to `bash -s -- <action> <base> <holder>` (also runnable locally by the tests).
# One deploy or rollback at a time: the lock is a directory, so taking it is atomic.
#   acquire  create <base>/.deploy.lock (fails when it exists)
#   release  remove it, but only when it is held under the same holder name
set -euo pipefail
action=$1
base=$2
holder=${3:-unknown}
cd -- "$base"
lock=.deploy.lock
case "$action" in
    acquire)
        if mkdir -- "$lock" 2>/dev/null; then
            printf '%s %s\n' "$holder" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" >"$lock/holder"
            echo "deploy lock taken by $holder"
        else
            echo "another deploy or rollback holds $base/$lock ($(cat -- "$lock/holder" 2>/dev/null || echo unknown holder))." >&2
            echo "If you are sure none is running (the earlier run was killed), remove it: rm -rf -- $base/$lock" >&2
            exit 25
        fi
        ;;
    release)
        if [ -d "$lock" ]; then
            read -r current_holder _ <"$lock/holder" 2>/dev/null || current_holder=""
            if [ "$current_holder" = "$holder" ]; then
                rm -rf -- "$lock"
                echo "deploy lock released"
            else
                echo "lock-release: the lock belongs to '$current_holder', not '$holder'; left as it is" >&2
            fi
        fi
        ;;
    *)
        echo "lock: unknown action $action" >&2
        exit 2
        ;;
esac
