# Runs ON THE SERVER, sent on stdin to `bash -s -- <base> [release id]`. Prints the release to roll back to (last line).
set -euo pipefail
base=$1
to=${2:-}
cd -- "$base"
cur=$(readlink current 2>/dev/null || true)
cur=${cur%/}
cur=${cur##*/}
target=$to
if [ -z "$target" ]; then
    prev=""
    for r in $(ls -1 releases | LC_ALL=C sort); do
        [[ $r =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{7,40}(-dirty)?$ ]] || continue
        if [ "$r" = "$cur" ]; then
            target=$prev
            break
        fi
        prev=$r
    done
fi
[ -n "$target" ] || { echo "there is no release before the current one to go back to" >&2; exit 40; }
[ "$target" != "$cur" ] || { echo "release $target is already the current one" >&2; exit 41; }
[ -f "releases/$target/vendor/autoload.php" ] && [ -e "releases/$target/.env" ] || { echo "release $target is missing or incomplete" >&2; exit 42; }
echo "$target"
