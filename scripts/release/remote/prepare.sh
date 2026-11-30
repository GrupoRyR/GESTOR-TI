# Runs ON THE SERVER, sent on stdin to `bash -s -- <base> <php> <mode>`; mode is "strict" or "first-install".
set -euo pipefail
base=$1
php=$2
mode=${3:-strict}
cd -- "$base"
if [ "$mode" = "first-install" ] && [ -e current ]; then
    echo "--first-install refused: $base/current already exists, so this is not a first install. Deploy without --first-install." >&2
    exit 24
fi
mkdir -p incoming releases shared backups
chmod 700 backups
test -f shared/.env || { echo "shared/.env is missing in $base: create it first (docs/DEPLOY.md, first install)" >&2; exit 20; }
chmod 600 shared/.env
"$php" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' </dev/null || { echo "PHP 8.3 or newer is required ($php)" >&2; exit 21; }
missing=$("$php" -r '$m = []; foreach (["ctype", "curl", "dom", "fileinfo", "filter", "hash", "iconv", "json", "libxml", "mbstring", "openssl", "pcre", "pdo", "pdo_mysql", "session", "tokenizer", "xml"] as $e) { if (!extension_loaded($e)) { $m[] = $e; } } echo implode(" ", $m);' </dev/null)
[ -z "$missing" ] || { echo "missing PHP extensions: $missing" >&2; exit 22; }
echo "server checks passed"
