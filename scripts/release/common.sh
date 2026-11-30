# shellcheck shell=bash
#
# Shared helpers of deploy.sh and rollback.sh. Source it, do not run it.
#
# Rules this file enforces for both scripts:
#   - Everything is a DRY RUN unless EXECUTE=1 (set only by an explicit --execute flag).
#   - Configuration comes only from an untracked deploy.conf (parsed as KEY=VALUE text, never sourced or evaluated)
#     or from environment variables; environment variables win.
#   - A missing value, a placeholder or an unsafe shape is refused before anything remote can run.
#   - Remote commands are built with printf %q and carry no secret: the only credentials involved stay in the server's
#     own .env and are read on the server.

CONFIG_KEYS=(SSH_TARGET REMOTE_BASE PHP_BIN KEEP_RELEASES HEALTH_URL)

# Key-auth only, never a password prompt; short timeouts so a wrong host fails fast.
SSH_OPTS=(-o BatchMode=yes -o ConnectTimeout=15 -o ServerAliveInterval=15 -o ServerAliveCountMax=4)

CONFIG_ERRORS=()

die() {
    printf '%s: %s\n' "${SCRIPT_NAME:-release}" "$*" >&2
    exit "${DIE_CODE:-2}"
}

# --- configuration ---------------------------------------------------------------------------------------------------

# Reads KEY=VALUE lines of $1 into the shell variables named in CONFIG_KEYS, unless the environment already set them.
# The file is text: nothing in it is ever executed or expanded.
load_config() {
    local file="$1" line key val k existing
    [ -f "$file" ] || return 0

    while IFS= read -r line || [ -n "$line" ]; do
        line="${line%$'\r'}"
        # skip blanks and comments
        if [[ "$line" =~ ^[[:space:]]*(#|$) ]]; then
            continue
        fi
        if [[ ! "$line" =~ ^[[:space:]]*([A-Z_]+)[[:space:]]*=[[:space:]]*(.*)$ ]]; then
            printf '%s: ignoring a line of %s that is not KEY=VALUE\n' "${SCRIPT_NAME:-release}" "$file" >&2
            continue
        fi
        key="${BASH_REMATCH[1]}"
        val="${BASH_REMATCH[2]}"
        val="${val%"${val##*[![:space:]]}"}"
        # Strip one pair of matching quotes.
        if [[ "$val" =~ ^\"(.*)\"$ ]] || [[ "$val" =~ ^\'(.*)\'$ ]]; then
            val="${BASH_REMATCH[1]}"
        fi

        local known=0
        for k in "${CONFIG_KEYS[@]}"; do
            if [ "$k" = "$key" ]; then
                known=1
            fi
        done
        if [ "$known" -eq 0 ]; then
            printf '%s: ignoring unknown key %s in %s\n' "${SCRIPT_NAME:-release}" "$key" "$file" >&2
            continue
        fi

        existing="${!key:-}"
        if [ -z "$existing" ]; then
            printf -v "$key" '%s' "$val"
        fi
    done <"$file"
}

# True (0) when the value is empty or looks like something to be filled in.
looks_like_placeholder() {
    local v lower
    v="$1"
    [ -n "$v" ] || return 0
    case "$v" in *'<'* | *'>'* | *'${'* | *'{{'* | *'}}'*) return 0 ;; esac
    lower="$(printf '%s' "$v" | tr '[:upper:]' '[:lower:]')"
    case "$lower" in
        *changeme* | *change_me* | *change-me* | *replace* | *placeholder* | *example* | *your-* | *your_* | *yourhost* | *todo* | *fixme* | *xxx*) return 0 ;;
    esac
    return 1
}

config_error() {
    CONFIG_ERRORS+=("$1")
}

# Fills CONFIG_ERRORS; the caller decides whether that is fatal (--execute) or only a note (dry run).
validate_config() {
    CONFIG_ERRORS=()
    local key val

    for key in "${CONFIG_KEYS[@]}"; do
        val="${!key:-}"
        if [ -z "$val" ]; then
            config_error "$key is missing"
        elif looks_like_placeholder "$val"; then
            config_error "$key still looks like a placeholder"
        fi
    done

    # Shape checks; they also keep anything exotic away from the remote shell.
    if [ -n "${SSH_TARGET:-}" ] && ! [[ "$SSH_TARGET" =~ ^[A-Za-z0-9][A-Za-z0-9._@-]*$ ]]; then
        config_error "SSH_TARGET must be an ssh alias or [user@]host (letters, digits, . _ @ -, not starting with -)"
    fi
    if [ -n "${REMOTE_BASE:-}" ]; then
        if ! [[ "$REMOTE_BASE" =~ ^/?([A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+$ ]] || [[ "/$REMOTE_BASE/" == *"/../"* ]] || [[ "/$REMOTE_BASE/" == *"/./"* ]] || [[ "$REMOTE_BASE" == -* ]]; then
            config_error "REMOTE_BASE must be a path of letters, digits, . _ - and / (no spaces, no .., not starting with -)"
        elif [[ "/$REMOTE_BASE/" =~ /(public_html|www|public|htdocs|html)/ ]]; then
            config_error "REMOTE_BASE must not be inside a web root (public_html, www, public, htdocs, html): backups, storage and releases would be reachable from the web"
        fi
    fi
    if [ -n "${PHP_BIN:-}" ] && ! [[ "$PHP_BIN" =~ ^[A-Za-z0-9._/][A-Za-z0-9._/-]*$ ]]; then
        config_error "PHP_BIN must be a command or path of letters, digits, . _ - and / (for example /usr/local/bin/ea-php83)"
    fi
    if [ -n "${KEEP_RELEASES:-}" ]; then
        if ! [[ "$KEEP_RELEASES" =~ ^[0-9]{1,2}$ ]] || [ "$((10#$KEEP_RELEASES))" -lt 2 ] || [ "$((10#$KEEP_RELEASES))" -gt 50 ]; then
            config_error "KEEP_RELEASES must be a whole number from 2 to 50 (at least the new and the previous release)"
        fi
    fi
    if [ -n "${HEALTH_URL:-}" ] && ! [[ "$HEALTH_URL" =~ ^https://[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(:[0-9]{1,5})?(/[A-Za-z0-9._~%/-]*)?$ ]]; then
        config_error "HEALTH_URL must be an https URL without query or credentials, for example https://<host>/up"
    fi
}

# Prints the errors and returns 0 when there are none.
report_config_errors() {
    local e
    [ "${#CONFIG_ERRORS[@]}" -eq 0 ] && return 0
    for e in "${CONFIG_ERRORS[@]}"; do
        printf '  - %s\n' "$e" >&2
    done
    return 1
}

# --- archive name ----------------------------------------------------------------------------------------------------

# tracker-apps-<gitsha>[-dirty]-<UTC stamp>.tar.gz  ->  ARCHIVE_NAME, RELEASE_ID=<stamp>-<gitsha>[-dirty]
parse_archive_name() {
    local base
    base="$(basename -- "$1")"
    if [[ "$base" =~ ^tracker-apps-([0-9a-f]{7,40}(-dirty)?)-([0-9]{8}T[0-9]{6}Z)\.tar\.gz$ ]]; then
        ARCHIVE_NAME="$base"
        RELEASE_ID="${BASH_REMATCH[3]}-${BASH_REMATCH[1]}"
        return 0
    fi
    return 1
}

# The UTC stamp of a well-formed archive name, or nothing.
archive_stamp() {
    local base
    base="$(basename -- "$1")"
    if [[ "$base" =~ ^tracker-apps-[0-9a-f]{7,40}(-dirty)?-([0-9]{8}T[0-9]{6}Z)\.tar\.gz$ ]]; then
        printf '%s' "${BASH_REMATCH[2]}"
    fi
}

# Newest well-formed archive of a directory BY THE UTC STAMP IN ITS NAME (not by the name: the git sha comes first and
# would order the files by sha). Names that do not match tracker-apps-<sha>[-dirty]-<stamp>.tar.gz are ignored. Equal
# stamps are broken by the full name, so the answer is at least deterministic. Prints nothing when there is none.
newest_archive() {
    local dir="$1" f stamp best="" best_stamp=""
    for f in "$dir"/tracker-apps-*.tar.gz; do
        [ -f "$f" ] || continue
        stamp="$(archive_stamp "$f")"
        [ -n "$stamp" ] || continue
        if [ -z "$best" ] || [[ "$stamp" > "$best_stamp" ]] || { [ "$stamp" = "$best_stamp" ] && [[ "$f" > "$best" ]]; }; then
            best="$f"
            best_stamp="$stamp"
        fi
    done
    printf '%s' "$best"
}

# --- printing and running --------------------------------------------------------------------------------------------

quote() {
    printf '%q' "$1"
}

# Prints "    $ <command>" with every argument shell-quoted.
show_command() {
    local out="" a
    for a in "$@"; do
        out+="$(printf '%q' "$a") "
    done
    printf '    $ %s\n' "${out% }"
}

show_body() {
    local line
    printf '      (script sent on stdin, nothing is stored on the server)\n'
    while IFS= read -r line; do
        printf '      | %s\n' "$line"
    done <<<"$1"
}

# Prints an ssh call with the remote command in single quotes, which reads better than backslash escapes.
show_ssh() {
    local cmd="$1" sq="'" esc
    esc="'\\''"
    printf '    $ ssh %s -- %s %s\n' "${SSH_OPTS[*]}" "$(printf '%q' "$SSH_TARGET")" "'${cmd//"$sq"/"$esc"}'"
}

# Runs a local command, or only shows it in a dry run.
local_command() {
    show_command "$@"
    if [ "${EXECUTE:-0}" -eq 1 ]; then
        "$@"
    fi
}

# Runs one command string on the server through ssh (stdin closed), or only shows it.
remote_command() {
    local cmd="$1"
    show_ssh "$cmd"
    if [ "${EXECUTE:-0}" -eq 1 ]; then
        ssh "${SSH_OPTS[@]}" -- "$SSH_TARGET" "$cmd" </dev/null
    fi
}

# Runs `bash -s -- <args>` on the server with $2 as the script on stdin, or only shows it. Arguments after $2 are
# paths and ids (never secrets): they are visible in the process list, the script body is not.
remote_script() {
    local body="$1" cmd="bash -s --" a
    shift
    for a in "$@"; do
        cmd+=" $(printf '%q' "$a")"
    done
    show_ssh "$cmd"
    show_body "$body"
    if [ "${EXECUTE:-0}" -eq 1 ]; then
        printf '%s\n' "$body" | ssh "${SSH_OPTS[@]}" -- "$SSH_TARGET" "$cmd"
    fi
}

# Like remote_script, but the body is scripts/release/remote/<name>.sh (the same file the tests run locally).
remote_script_file() {
    local name="$1" body
    shift
    body="$(cat -- "$SCRIPT_DIR/remote/$name.sh")"
    remote_script "$body" "$@"
}

# Sends scripts/release/remote/<name>.sh to the server without printing it (used by the exit handler). Needs EXECUTE=1.
remote_script_quiet() {
    local name="$1" cmd="bash -s --" a
    shift
    for a in "$@"; do
        cmd+=" $(printf '%q' "$a")"
    done
    ssh "${SSH_OPTS[@]}" -- "$SSH_TARGET" "$cmd" <"$SCRIPT_DIR/remote/$name.sh"
}

# `cd <dir> && <php> artisan <args>` as a remote command string.
artisan_string() {
    local dir="$1" s a
    shift
    s="cd -- $(printf '%q' "$dir") && $(printf '%q' "$PHP_BIN") artisan"
    for a in "$@"; do
        s+=" $(printf '%q' "$a")"
    done
    printf '%s' "$s"
}

# The atomic symlink switch: build the new link beside `current`, then rename it over `current`.
switch_string() {
    local base="$1" id="$2"
    printf 'cd -- %s && ln -sfn %s current.next && mv -T current.next current' \
        "$(printf '%q' "$base")" "$(printf '%q' "releases/$id")"
}

# HEALTH_URL must answer 200. Honest about what that proves: only that the app answers there. PHP's realpath cache and
# OPcache can keep serving the OLD release for a while after the symlink switch, and /up carries no release identity, so
# the check first waits (HEALTH_WAIT_SECONDS, default 120 = the default realpath_cache_ttl) and then retries a few times.
# It does NOT prove that the new release is the one answering: confirm that with the smoke checks of docs/DEPLOY.md.
health_check() {
    local tries=5 i code wait="${HEALTH_WAIT_SECONDS:-120}"
    local cmd=(curl --silent --show-error --output /dev/null --write-out '%{http_code}' --proto '=https' --max-redirs 0 --max-time 20 -- "$HEALTH_URL")
    show_command "${cmd[@]}"
    printf '      (first waits %s s so PHP caches can expire, then expects HTTP 200; up to %s tries, 3 seconds apart)\n' "$wait" "$tries"
    printf '      NOTE: this proves the app answers on that URL. It does NOT prove the new release is the one answering.\n'
    if [ "${EXECUTE:-0}" -ne 1 ]; then
        return 0
    fi
    if [ "$wait" -gt 0 ]; then
        printf '    waiting %s s before the health check (PHP realpath cache and OPcache)...\n' "$wait"
        sleep "$wait"
    fi
    for ((i = 1; i <= tries; i++)); do
        code="$("${cmd[@]}" 2>/dev/null || true)"
        if [ "$code" = "200" ]; then
            printf '    health check passed (HTTP 200). Now run the smoke checks of docs/DEPLOY.md to confirm the new release is live.\n'
            return 0
        fi
        printf '    health check try %s/%s: HTTP %s\n' "$i" "$tries" "${code:-none}"
        sleep "${HEALTH_RETRY_SECONDS:-3}"
    done
    return 1
}

# Absolute path of an existing file, in the form the local shell (and scp) understands.
absolute_path() {
    local dir base
    dir="$(dirname -- "$1")"
    base="$(basename -- "$1")"
    (cd -- "$dir" 2>/dev/null && printf '%s/%s' "$PWD" "$base")
}
