# Runs ON THE SERVER, sent on stdin to `bash -s -- <base> <release id> <archive name>`.
set -euo pipefail
base=$1
id=$2
name=$3
cd -- "$base"
test ! -e "releases/$id" || { echo "releases/$id already exists" >&2; exit 23; }
mkdir "releases/$id"
trap 'rc=$?; if [ "$rc" -ne 0 ]; then rm -rf -- "releases/$id"; fi' EXIT
tar -xzf "incoming/$name" -C "releases/$id"
find "releases/$id" -type d -exec chmod 755 {} +
find "releases/$id" -type f -exec chmod 644 {} +
(cd -- "releases/$id" && sha256sum --check --quiet MANIFEST.sha256)
echo "extracted and verified"
