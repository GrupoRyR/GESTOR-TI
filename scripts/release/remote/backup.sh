# Runs ON THE SERVER, sent on stdin to `bash -s -- <base> <release id> <php> <backup file name>`.
# A finished backup is NEVER overwritten or deleted by this script. The name is unique per run (the caller adds the time
# and a random part); the dump is created exclusively as <name>.partial, checked, and only then renamed into place. On
# failure only the .partial of THIS run is removed.
set -euo pipefail
umask 077
base=$1
id=$2
php=$3
name=$4
[[ $name =~ ^pre-migrate-[0-9A-Za-z._-]+\.sql\.gz$ ]] || { echo "backup: unsafe backup name" >&2; exit 35; }
cd -- "$base/releases/$id"
out="$base/backups/$name"
partial="$out.partial"
if [ -e "$out" ] || [ -e "$partial" ]; then
    echo "backup: $name already exists; refusing to touch it" >&2
    exit 34
fi
command -v mysqldump >/dev/null 2>&1 || { echo "mysqldump is not available on this server. --skip-backup skips this step, but it is discouraged: without a dump a failed migration cannot be undone." >&2; exit 30; }
cnf=$(mktemp "${TMPDIR:-/tmp}/dbcnf.XXXXXX")
own_partial=0
cleanup() {
    rm -f -- "$cnf"
    if [ "$own_partial" = "1" ]; then
        rm -f -- "$partial"
    fi
}
trap cleanup EXIT
# Laravel itself reads .env and writes a private client option file; the password never appears in a command line.
db=$(CNF_PATH="$cnf" "$php" -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$c = config("database.connections." . config("database.default"));
if (!in_array($c["driver"] ?? "", ["mysql", "mariadb"], true)) { fwrite(STDERR, "the database driver is not MySQL/MariaDB\n"); exit(31); }
$q = fn ($v) => "\"" . addcslashes((string) $v, "\\\"") . "\"";
$lines = ["[client]", "user=" . $q($c["username"] ?? ""), "password=" . $q($c["password"] ?? "")];
if (!empty($c["unix_socket"])) { $lines[] = "socket=" . $q($c["unix_socket"]); } else { $lines[] = "host=" . $q($c["host"] ?? "localhost"); $lines[] = "port=" . $q($c["port"] ?? "3306"); }
file_put_contents(getenv("CNF_PATH"), implode("\n", $lines) . "\n");
echo $c["database"];
' </dev/null)
[ -n "$db" ] || { echo "could not read the database name" >&2; exit 32; }
help=$(mysqldump --help </dev/null 2>&1 || true)
extra=()
case "$help" in *--no-tablespaces*) extra+=(--no-tablespaces) ;; esac
case "$help" in *column-statistics*) extra+=(--column-statistics=0) ;; esac
# Exclusive creation: fails if the file appeared in the meantime.
( set -o noclobber; : >"$partial" ) || { echo "backup: could not create $partial exclusively" >&2; exit 34; }
own_partial=1
if mysqldump --defaults-extra-file="$cnf" --single-transaction --quick --routines --triggers --events --default-character-set=utf8mb4 ${extra[@]+"${extra[@]}"} "$db" </dev/null | gzip -c >|"$partial"; then
    :
else
    echo "mysqldump failed; no backup was written" >&2
    exit 33
fi
if ! gzip -t "$partial" || [ ! -s "$partial" ]; then
    echo "the dump is empty or corrupt; no backup was written" >&2
    exit 33
fi
mv -n -- "$partial" "$out"
if [ ! -e "$out" ] || [ -e "$partial" ]; then
    echo "backup: could not move the dump into place" >&2
    exit 36
fi
own_partial=0
echo "backup written to $out ($(wc -c <"$out") bytes, gzip)"
