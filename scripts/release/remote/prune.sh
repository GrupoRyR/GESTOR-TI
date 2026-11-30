# Runs ON THE SERVER, sent on stdin to `bash -s -- <base> <keep> <archive name>`.
# Keeps the <keep> newest releases plus the current one and the one just before it (the rollback target), and removes
# this run's uploaded archive. Backups are never touched here.
set -euo pipefail
base=$1
keep=$2
name=$3
cd -- "$base"
current=$(readlink current 2>/dev/null || true)
current=${current%/}
current=${current##*/}
releases=()
for r in $(ls -1 releases | LC_ALL=C sort); do
    [[ $r =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{7,40}(-dirty)?$ ]] || continue
    releases+=("$r")
done
total=${#releases[@]}
protected=" $current "
for ((i = 0; i < total; i++)); do
    if [ "${releases[$i]}" = "$current" ] && [ "$i" -gt 0 ]; then
        protected+="${releases[$((i - 1))]} "
    fi
done
for ((i = 0; i < total; i++)); do
    r=${releases[$i]}
    rank=$((total - i))
    if [ "$rank" -le "$keep" ]; then
        continue
    fi
    case "$protected" in *" $r "*) continue ;; esac
    rm -rf -- "releases/$r"
    echo "removed releases/$r"
done
rm -f -- "incoming/$name" "incoming/$name.sha256"
echo "kept the $keep newest releases, the current one and its predecessor"
