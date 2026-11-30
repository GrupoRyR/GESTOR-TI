#!/usr/bin/env bash
#
# Build the production release archive of this project. Local only: it never contacts a server.
#
# Usage (from the repository root):
#   bash scripts/release/build.sh [options]
#
# Options:
#   --allow-dirty     Build from a tree with uncommitted or untracked files (the archive then carries those files
#                     and RELEASE_INFO says dirty=true). Without it a dirty tree is refused.
#   --skip-composer   Do not run `composer install --no-dev --optimize-autoloader --no-interaction`.
#                     The archive will have no vendor/ unless the repository tracks one. Diagnostics and tests only.
#   --skip-npm        Do not run `npm ci` and `npm run build`; reuse the public/build already built in the working tree
#                     (refused when a file under resources/ is newer than public/build/manifest.json).
#   --with-tests      Run `php artisan test` in the repository (dev dependencies) before building; a failure stops.
#   --out DIR         Directory for the archive (default: dist/ in the repository, which is git-ignored).
#   --keep-workdir    Keep the temporary copy (to inspect it).
#   -h, --help        Show this help.
#
# How it works: the files git knows about (tracked, plus untracked-but-not-ignored) are copied to a TEMPORARY directory.
# composer and npm run THERE, so your working tree keeps its dev vendor/ and node_modules/ and is never altered. Only an
# allow-list of paths is packaged (app, bootstrap, config, database, public, resources/views, routes, storage skeleton,
# vendor, artisan, composer.json, composer.lock); .env*, .git, tests, odd, .atl, node_modules, dist, docs, front-end sources
# and every runtime file (logs, sessions, caches) are left out.
#
# Output: <out>/tracker-apps-<gitsha>-<UTC timestamp>.tar.gz and a .sha256 next to it. Inside the archive:
# MANIFEST.sha256 (sha256 of every file) and RELEASE_INFO (git sha, branch, build time, PHP and composer versions).

set -euo pipefail

usage() {
    sed -n '2,/^$/p' "${BASH_SOURCE[0]}" | sed -e '/^$/d' -e 's/^# \{0,1\}//' -e '/^!/d'
}

die() {
    printf 'build: %s\n' "$*" >&2
    exit 1
}

info() {
    printf 'build: %s\n' "$*" >&2
}

ALLOW_DIRTY=0
SKIP_COMPOSER=0
SKIP_NPM=0
WITH_TESTS=0
KEEP_WORKDIR=0
OUT_DIR=""

while [ $# -gt 0 ]; do
    case "$1" in
        --allow-dirty) ALLOW_DIRTY=1 ;;
        --skip-composer) SKIP_COMPOSER=1 ;;
        --skip-npm) SKIP_NPM=1 ;;
        --with-tests) WITH_TESTS=1 ;;
        --keep-workdir) KEEP_WORKDIR=1 ;;
        --out)
            [ $# -ge 2 ] || die "--out needs a directory"
            OUT_DIR="$2"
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

# Paths packaged into the archive (relative to the repository root). Anything not listed here is never shipped.
ALLOW_LIST=(app bootstrap config database public resources/views routes storage vendor artisan composer.json composer.lock)

# Directories every release must have, with a .gitignore that keeps them in the archive but empty of contents.
SKELETON_DIRS=(
    bootstrap/cache
    storage/app/private
    storage/app/public
    storage/framework/cache/data
    storage/framework/sessions
    storage/framework/views
    storage/logs
)

# Removes from the staged tree everything that must not reach production, even if it slipped past the allow-list
# (for example an untracked file added with --allow-dirty). One place, so a missing rule is easy to see.
prune_stage() {
    local stage="$1"

    # Environment files at any depth: the real .env lives on the server only.
    find "$stage" \( -name '.env' -o -name '.env.*' \) -type f -delete
    # Version control metadata at any depth.
    find "$stage" \( -name '.git' -o -name '.gitmodules' \) -prune -exec rm -rf {} +
    # Editor and OS litter.
    find "$stage" \( -name '.DS_Store' -o -name 'Thumbs.db' \) -type f -delete
    # Runtime data: only the .gitignore placeholders of storage/ and bootstrap/cache/ travel.
    if [ -d "$stage/storage" ]; then
        find "$stage/storage" -type f ! -name '.gitignore' -delete
    fi
    if [ -d "$stage/bootstrap/cache" ]; then
        find "$stage/bootstrap/cache" -type f ! -name '.gitignore' -delete
    fi
    # Development leftovers inside public/ and database/.
    rm -f "$stage/public/hot"
    rm -rf "$stage/public/storage"
    if [ -d "$stage/database" ]; then
        find "$stage/database" -type f \( -name '*.sqlite' -o -name '*.sqlite3' -o -name '*.sqlite-journal' -o -name '*.db' \) -delete
    fi
    # Secrets and dumps that must never be shipped, anywhere outside vendor/ (third-party packages keep what they need).
    # database/schema/*.sql is a schema dump that `migrate` can load, so it stays. (-exec, because -delete would disable -prune.)
    find "$stage" -path "$stage/vendor" -prune -o -type f \( -name '*.pem' -o -name '*.key' -o -name '*.log' -o -name 'auth.json' -o \( -name '*.sql' ! -path "$stage/database/schema/*" \) \) -exec rm -f {} +
}

ensure_skeleton() {
    local stage="$1" dir
    for dir in "${SKELETON_DIRS[@]}"; do
        mkdir -p "$stage/$dir"
        if [ ! -f "$stage/$dir/.gitignore" ]; then
            printf '*\n!.gitignore\n' >"$stage/$dir/.gitignore"
        fi
    done
}

# ---------------------------------------------------------------------------------------------------------------------
# 1. Where are we, and is the tree acceptable?
# ---------------------------------------------------------------------------------------------------------------------
command -v git >/dev/null 2>&1 || die "git is required"
git rev-parse --show-toplevel >/dev/null 2>&1 || die "not inside a git repository; run this from the repository root"
[ -z "$(git rev-parse --show-prefix)" ] || die "run this from the repository root, not from a subdirectory"
[ -f artisan ] && [ -f composer.json ] || die "run this from the repository root (artisan and composer.json not found here)"

ROOT="$PWD"
DIRTY=false
if [ -n "$(git status --porcelain --untracked-files=all)" ]; then
    if [ "$ALLOW_DIRTY" -ne 1 ]; then
        die "the working tree has uncommitted or untracked files; commit them, or pass --allow-dirty to package them anyway"
    fi
    DIRTY=true
    info "WARNING: building from a dirty tree; RELEASE_INFO will say dirty=true"
fi

GIT_SHA="$(git rev-parse --short=12 HEAD)"
GIT_BRANCH="$(git rev-parse --abbrev-ref HEAD)"
COMMIT_TS="$(git log -1 --format=%ct)"
BUILD_TIME="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
NAME_SHA="$GIT_SHA"
if [ "$DIRTY" = true ]; then
    NAME_SHA="${GIT_SHA}-dirty"
fi
ARCHIVE_NAME="tracker-apps-${NAME_SHA}-${STAMP}.tar.gz"

if [ -z "$OUT_DIR" ]; then
    OUT_DIR="$ROOT/dist"
fi

# ---------------------------------------------------------------------------------------------------------------------
# 2. Optional test run (in the repository: it needs the dev dependencies)
# ---------------------------------------------------------------------------------------------------------------------
if [ "$WITH_TESTS" -eq 1 ]; then
    info "running php artisan test"
    php artisan test || die "the test suite failed; nothing was built"
fi

# ---------------------------------------------------------------------------------------------------------------------
# 3. Temporary copy of the tracked files; composer and npm run there
# ---------------------------------------------------------------------------------------------------------------------
WORK="$(mktemp -d "${TMPDIR:-/tmp}/tracker-build.XXXXXX")"
cleanup() {
    if [ "$KEEP_WORKDIR" -eq 1 ]; then
        info "temporary copy kept at $WORK"
    else
        rm -rf "$WORK"
    fi
}
trap cleanup EXIT

SRC="$WORK/src"
STAGE="$WORK/stage"
mkdir -p "$SRC" "$STAGE"

# Tracked files plus untracked files that .gitignore does not hide, minus files deleted in the working tree.
while IFS= read -r -d '' file; do
    if [ -e "$file" ] || [ -L "$file" ]; then
        printf '%s\0' "$file"
    fi
done < <(git ls-files -z --cached --others --exclude-standard) >"$WORK/filelist"
tar --null -T "$WORK/filelist" -cf - | tar -xf - -C "$SRC"

PUBLIC_BUILD="npm"
if [ "$SKIP_NPM" -eq 1 ]; then
    info "skipping npm; reusing public/build from the working tree if present"
    PUBLIC_BUILD="repository"
    if [ ! -e "$SRC/public/build" ] && [ -d "$ROOT/public/build" ]; then
        # The reused assets must not be older than the sources they were built from.
        if [ -f "$ROOT/public/build/manifest.json" ] && [ -d "$ROOT/resources" ]; then
            stale="$(find "$ROOT/resources" -type f -newer "$ROOT/public/build/manifest.json" -print -quit)"
            if [ -n "$stale" ]; then
                die "public/build is older than ${stale#"$ROOT"/}: run npm run build (or build without --skip-npm) so the package does not ship stale CSS and JS"
            fi
        fi
        mkdir -p "$SRC/public"
        cp -R "$ROOT/public/build" "$SRC/public/build"
        PUBLIC_BUILD="working-tree"
    fi
else
    command -v npm >/dev/null 2>&1 || die "npm is required (or pass --skip-npm)"
    info "npm ci && npm run build (in the temporary copy)"
    (cd "$SRC" && npm ci && npm run build)
fi

if [ "$SKIP_COMPOSER" -eq 1 ]; then
    info "WARNING: --skip-composer; the archive will not have a production vendor/ unless the repository tracks one"
else
    command -v composer >/dev/null 2>&1 || die "composer is required (or pass --skip-composer)"
    info "composer install --no-dev (in the temporary copy)"
    (cd "$SRC" && composer install --no-dev --optimize-autoloader --no-interaction)
fi

[ -s "$SRC/public/build/manifest.json" ] || die "public/build/manifest.json is missing; the front end is not built (run without --skip-npm, or run npm run build first)"
if [ ! -f "$SRC/vendor/autoload.php" ]; then
    if [ "$SKIP_COMPOSER" -eq 1 ]; then
        info "WARNING: no vendor/autoload.php in the package"
    else
        die "vendor/autoload.php is missing after composer install"
    fi
fi

# ---------------------------------------------------------------------------------------------------------------------
# 4. Stage only the allow-list, prune, add the skeleton, MANIFEST and RELEASE_INFO
# ---------------------------------------------------------------------------------------------------------------------
present=()
for path in "${ALLOW_LIST[@]}"; do
    if [ -e "$SRC/$path" ]; then
        present+=("$path")
    fi
done
tar -C "$SRC" -cf - "${present[@]}" | tar -C "$STAGE" -xf -

prune_stage "$STAGE"
ensure_skeleton "$STAGE"

{
    printf 'git_sha=%s\n' "$GIT_SHA"
    printf 'git_branch=%s\n' "$GIT_BRANCH"
    printf 'dirty=%s\n' "$DIRTY"
    printf 'build_time_utc=%s\n' "$BUILD_TIME"
    printf 'php_version=%s\n' "$(php -v 2>/dev/null | head -n 1 || true)"
    printf 'composer_version=%s\n' "$(composer --version --no-ansi 2>/dev/null | head -n 1 || true)"
    printf 'public_build=%s\n' "$PUBLIC_BUILD"
    printf 'node_version=%s\n' "$(node --version 2>/dev/null | head -n 1 || true)"
} >"$STAGE/RELEASE_INFO"

# MANIFEST.sha256 lists every file except itself; `sha256sum -c MANIFEST.sha256` verifies a release directory.
(cd "$STAGE" && find . -type f ! -name 'MANIFEST.sha256' -print0 | LC_ALL=C sort -z | xargs -0 sha256sum >MANIFEST.sha256)

# ---------------------------------------------------------------------------------------------------------------------
# 5. Archive and checksum
# ---------------------------------------------------------------------------------------------------------------------
mkdir -p "$OUT_DIR"
ARCHIVE="$OUT_DIR/$ARCHIVE_NAME"
tar --sort=name --owner=0 --group=0 --numeric-owner --mtime="@$COMMIT_TS" -C "$STAGE" -cf - . | gzip -n -9 >"$ARCHIVE"
(cd "$OUT_DIR" && sha256sum "$ARCHIVE_NAME" >"$ARCHIVE_NAME.sha256")

SIZE="$(wc -c <"$ARCHIVE" | tr -d ' ')"
SHA="$(cut -d' ' -f1 "$ARCHIVE.sha256")"
info "archive:  $ARCHIVE"
info "size:     $SIZE bytes"
info "sha256:   $SHA"
info "commit:   $GIT_SHA on $GIT_BRANCH (dirty=$DIRTY)"
info "your working tree was not changed (composer and npm ran in a temporary copy)"
printf '%s\n' "$ARCHIVE"
