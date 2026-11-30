# Runs ON THE SERVER, sent on stdin to `bash -s -- <base> <release id>`.
# Removes a release folder that a failed deploy left behind, but ONLY when `current` demonstrably does not point to it.
# When that cannot be established (current exists but is not a readable symlink) the folder is left and the operator is told.
set -euo pipefail
base=$1
id=$2
[[ $id =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{7,40}(-dirty)?$ ]] || { echo "cleanup-guard: unsafe release id" >&2; exit 2; }
cd -- "$base"
rel="releases/$id"
if [ ! -d "$rel" ]; then
    echo "cleanup-guard: $rel does not exist; nothing to remove"
    exit 0
fi
if target=$(readlink current 2>/dev/null); then
    target=${target%/}
    target=${target##*/}
    if [ "$target" = "$id" ]; then
        echo "cleanup-guard: current points to $id, so the switch happened. NOT removing it." >&2
        exit 0
    fi
elif [ -e current ]; then
    echo "cleanup-guard: current exists but is not a readable symlink. Leaving $rel in place; check: ls -ld $base/current" >&2
    exit 0
fi
if next=$(readlink current.next 2>/dev/null) && [ "${next##*/}" = "$id" ]; then
    rm -f -- current.next
fi
rm -rf -- "$rel"
echo "cleanup-guard: removed $rel (current does not point to it)"
