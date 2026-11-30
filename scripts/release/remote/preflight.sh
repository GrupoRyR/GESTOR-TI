# Runs ON THE SERVER, sent on stdin to `bash -s -- <base> <release id> <php> <mode>`; mode is "strict" or "first-install".
# strict: any FAIL, any crash, any unreadable report aborts. first-install: only company_tenant and admin_signin may FAIL
# (tenants and the admin cannot exist before the first migrate); a crash, or a report that is not valid JSON of the
# expected shape, still aborts.
set -uo pipefail
base=$1
id=$2
php=$3
mode=${4:-strict}
cd -- "$base/releases/$id" || exit 1
allowed=""
if [ "$mode" = "first-install" ]; then
    allowed="company_tenant,admin_signin"
fi
out=$("$php" artisan app:preflight --json --no-ansi </dev/null) && rc=0 || rc=$?
printf '%s' "$out" | ALLOWED="$allowed" "$php" -r '
$raw = stream_get_contents(STDIN);
$j = json_decode($raw, true);
if (!is_array($j) || !isset($j["checks"]) || !is_array($j["checks"]) || $j["checks"] === []) { fwrite(STDERR, "preflight: the report is missing or malformed\n"); exit(2); }
$allowed = array_filter(explode(",", (string) getenv("ALLOWED")));
$blocking = [];
foreach ($j["checks"] as $c) {
    if (!is_array($c) || !isset($c["id"], $c["status"]) || !is_string($c["id"]) || !in_array($c["status"], ["pass", "warn", "fail"], true)) { fwrite(STDERR, "preflight: a check has an unexpected shape\n"); exit(2); }
    echo strtoupper($c["status"]), "  ", str_pad($c["id"], 22), " ", (string) ($c["label"] ?? ""), "\n";
    if ($c["status"] === "fail" && !in_array($c["id"], $allowed, true)) { $blocking[] = $c["id"]; }
}
if ($blocking !== []) { fwrite(STDERR, "preflight FAIL (blocking): " . implode(", ", $blocking) . "\n"); exit(1); }
exit(0);
'
parse=$?
if [ "$parse" -ne 0 ]; then
    exit 1
fi
if [ "$mode" = "first-install" ]; then
    if [ "$rc" -ne 0 ] && [ "$rc" -ne 1 ]; then
        echo "preflight: app:preflight ended with exit code $rc, which is a crash, not a report" >&2
        exit 1
    fi
    echo "first install: company_tenant and admin_signin may fail until they are configured after the switch"
    exit 0
fi
if [ "$rc" -ne 0 ]; then
    echo "preflight: app:preflight exited with $rc" >&2
    exit 1
fi
exit 0
