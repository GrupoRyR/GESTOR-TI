<?php

namespace App\Support\Preflight;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use App\Support\Corrections\CorrectionImageStore;
use App\Support\Hardening\AuditTriggers;
use App\Support\Hardening\TrustedProxies;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read-only production readiness checks. Nothing is written, nothing is sent and no secret is ever returned: a detail
 * names a setting (`MICROSOFT_CLIENT_SECRET`), a host, a count or an exception CLASS, never a configured value.
 *
 * Every check is a small public method returning a {@see Check}, so each can be tested alone; `run()` calls them all,
 * and a check that throws becomes a FAIL instead of ending the run.
 */
class Preflight
{
    private const README = 'README, section "Hardening"';

    /** @var list<string>|null absolute paths that must be writable */
    private ?array $writablePaths;

    private ?bool $databaseUp = null;

    /** @var Closure(string): (string|false) reads a PHP setting by name, like ini_get() */
    private Closure $iniReader;

    /**
     * @param  list<string>|null  $writablePaths  for tests; the default is the folders the app writes to
     * @param  (Closure(string): (string|false))|null  $iniReader  for tests; the default is ini_get(), so the real PHP limits
     */
    public function __construct(?array $writablePaths = null, ?Closure $iniReader = null)
    {
        $this->writablePaths = $writablePaths;
        $this->iniReader = $iniReader ?? static fn (string $name): string|false => ini_get($name);
    }

    /** @return list<Check> */
    public function run(): array
    {
        $this->databaseUp = null;

        $checks = [
            'environment' => $this->environment(...), 'debug' => $this->debug(...), 'app_key' => $this->appKey(...),
            'app_url' => $this->appUrl(...), 'session_cookie' => $this->sessionCookie(...),
            'microsoft_credentials' => $this->microsoftCredentials(...), 'microsoft_redirect' => $this->microsoftRedirect(...),
            'database' => $this->database(...), 'migrations' => $this->migrations(...), 'queue' => $this->queue(...),
            'session_driver' => $this->sessionDriver(...), 'cache_store' => $this->cacheStore(...),
            'writable_paths' => $this->writablePaths(...), 'vite_manifest' => $this->viteManifest(...),
            'company_tenant' => $this->companyTenant(...), 'admin_signin' => $this->adminSignin(...),
            'graph_mail' => $this->graphMail(...), 'graph_inbound' => $this->graphInbound(...),
            'audit_trigger' => $this->auditTrigger(...), 'timezone' => $this->timezone(...),
            'trusted_proxies' => $this->trustedProxies(...), 'hsts' => $this->hsts(...),
            'upload_limits' => $this->uploadLimits(...),
        ];

        $results = [];
        foreach ($checks as $id => $check) {
            $results[] = $this->guard($id, $check);
        }

        return $results;
    }

    public function environment(): Check
    {
        $env = (string) config('app.env');

        return $env === 'production'
            ? Check::pass('environment', 'APP_ENV is production', 'production')
            : Check::fail('environment', 'APP_ENV is production', 'APP_ENV is "'.$env.'"; set APP_ENV=production on the server.');
    }

    public function debug(): Check
    {
        return config('app.debug') === false
            ? Check::pass('debug', 'APP_DEBUG is false', 'off')
            : Check::fail('debug', 'APP_DEBUG is false', 'Debug mode is on (or not explicitly false): pages would show stack traces and settings. Set APP_DEBUG=false.');
    }

    public function appKey(): Check
    {
        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            return Check::fail('app_key', 'APP_KEY is set', 'APP_KEY is empty. Run `php artisan key:generate` once (never on a server that already has data: it would invalidate sessions and the reply tags).');
        }

        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

        return is_string($raw) && Encrypter::supported($raw, (string) config('app.cipher'))
            ? Check::pass('app_key', 'APP_KEY is set', 'set, valid for '.config('app.cipher'))
            : Check::fail('app_key', 'APP_KEY is set', 'APP_KEY is set but is not a valid key for '.config('app.cipher').' (wrong length or encoding).');
    }

    public function appUrl(): Check
    {
        $parts = parse_url((string) config('app.url'));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (($parts['scheme'] ?? '') !== 'https' || $host === '') {
            return Check::fail('app_url', 'APP_URL is https', 'APP_URL must be the public https address (https://host), without a path.');
        }

        if ($this->isLocalHost($host)) {
            return Check::fail('app_url', 'APP_URL is https', 'APP_URL points at a local host ('.$host.'): links in e-mails and the sign-in redirect would be wrong.');
        }

        return Check::pass('app_url', 'APP_URL is https', $host);
    }

    public function sessionCookie(): Check
    {
        return config('session.secure') === true
            ? Check::pass('session_cookie', 'Session cookie is Secure', 'Secure')
            : Check::fail('session_cookie', 'Session cookie is Secure', 'The session cookie would be sent over plain http. Use an https APP_URL (it turns the flag on) and remove SESSION_SECURE_COOKIE=false.');
    }

    public function microsoftCredentials(): Check
    {
        $missing = [];
        foreach (['client_id' => 'MICROSOFT_CLIENT_ID', 'client_secret' => 'MICROSOFT_CLIENT_SECRET', 'redirect_uri' => 'MICROSOFT_REDIRECT_URI'] as $key => $env) {
            if (trim((string) config("microsoft.$key")) === '') {
                $missing[] = $env;
            }
        }

        return $missing === []
            ? Check::pass('microsoft_credentials', 'Microsoft sign-in is configured', 'client id, secret and redirect URI are set')
            : Check::fail('microsoft_credentials', 'Microsoft sign-in is configured', 'Not set: '.implode(', ', $missing).'.');
    }

    public function microsoftRedirect(): Check
    {
        $redirect = parse_url((string) config('microsoft.redirect_uri'));
        $app = parse_url((string) config('app.url'));

        if (trim((string) config('microsoft.redirect_uri')) === '') {
            return Check::fail('microsoft_redirect', 'Microsoft redirect URI is https on the app host', 'MICROSOFT_REDIRECT_URI is not set.');
        }

        if (($redirect['scheme'] ?? '') !== 'https') {
            return Check::fail('microsoft_redirect', 'Microsoft redirect URI is https on the app host', 'MICROSOFT_REDIRECT_URI must start with https://.');
        }

        $redirectHost = strtolower((string) ($redirect['host'] ?? ''));
        $appHost = strtolower((string) ($app['host'] ?? ''));

        if ($redirectHost === '' || $redirectHost !== $appHost) {
            return Check::fail('microsoft_redirect', 'Microsoft redirect URI is https on the app host', 'The redirect URI host ('.($redirectHost ?: 'none').') is not the APP_URL host ('.($appHost ?: 'none').').');
        }

        $expectedPath = route('auth.microsoft.callback', [], false);
        $redirectPath = (string) ($redirect['path'] ?? '');

        return $redirectPath === $expectedPath
            ? Check::pass('microsoft_redirect', 'Microsoft redirect URI is https on the app host', $redirectHost.$redirectPath)
            : Check::fail('microsoft_redirect', 'Microsoft redirect URI is https on the app host', 'The redirect URI path ('.($redirectPath ?: 'none').') is not the callback route the app serves ('.$expectedPath.'): Microsoft would send the user to a page that cannot finish the sign-in.');
    }

    public function database(): Check
    {
        return $this->databaseIsUp()
            ? Check::pass('database', 'Database is reachable', (string) config('database.default'))
            : Check::fail('database', 'Database is reachable', 'The connection failed ('.$this->databaseError.'). Check DB_* in .env.');
    }

    public function migrations(): Check
    {
        $label = 'All migrations have run';

        if (! $this->databaseIsUp()) {
            return Check::fail('migrations', $label, 'Database unavailable.');
        }

        $migrator = app('migrator');

        if (! $migrator->repositoryExists()) {
            return Check::fail('migrations', $label, 'The migrations table does not exist: run `php artisan migrate --force`.');
        }

        $files = $migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]);
        $pending = array_values(array_diff(array_keys($files), $migrator->getRepository()->getRan()));

        return $pending === []
            ? Check::pass('migrations', $label, count($files).' migrations, none pending')
            : Check::fail('migrations', $label, count($pending).' pending: '.implode(', ', array_slice($pending, 0, 5)).(count($pending) > 5 ? ', ...' : '').'. Run `php artisan migrate --force`.');
    }

    public function queue(): Check
    {
        $driver = (string) config('queue.default');
        $label = 'QUEUE_CONNECTION is database';

        return match ($driver) {
            'database' => Check::pass('queue', $label, 'database'),
            'sync' => Check::warn('queue', $label, 'QUEUE_CONNECTION=sync: e-mails are sent inside the request that creates them and a Graph outage slows the page. Use database with the `queue:work --stop-when-empty` cron line.'),
            'null' => Check::fail('queue', $label, 'QUEUE_CONNECTION=null drops every job: no e-mail would ever be sent.'),
            default => Check::warn('queue', $label, 'QUEUE_CONNECTION="'.$driver.'" is not the one the runbook assumes (database + cron); make sure a worker is running.'),
        };
    }

    public function sessionDriver(): Check
    {
        $driver = (string) config('session.driver');

        return match ($driver) {
            'array' => Check::fail('session_driver', 'SESSION_DRIVER keeps sessions', 'The array driver forgets every session at the end of the request: nobody could stay signed in.'),
            'null' => Check::fail('session_driver', 'SESSION_DRIVER keeps sessions', 'The null driver stores no session at all: nobody could stay signed in.'),
            default => Check::pass('session_driver', 'SESSION_DRIVER keeps sessions', $driver),
        };
    }

    public function cacheStore(): Check
    {
        $label = 'CACHE_STORE keeps data between requests';
        $name = (string) config('cache.default');

        try {
            // Resolved, not compared as a string: a typo, an undefined store or a store named otherwise but backed by the
            // array or null driver must not pass. Building a store opens no connection.
            $store = Cache::store($name)->getStore();
        } catch (Throwable $e) {
            // The class only: the message names the store and may carry a path or a host.
            return Check::fail('cache_store', $label, 'The default cache store cannot be built ('.$e::class.'). Check CACHE_STORE and config/cache.php.');
        }

        return match (true) {
            $store instanceof ArrayStore => Check::fail('cache_store', $label, 'The array store forgets everything at the end of the request: locks, the poller cursor, rate limits and the sign-in state would not work.'),
            $store instanceof NullStore => Check::fail('cache_store', $label, 'The null store keeps nothing: locks, the poller cursor, rate limits and the sign-in state would not work.'),
            default => Check::pass('cache_store', $label, $name),
        };
    }

    public function writablePaths(): Check
    {
        $paths = $this->writablePaths ?? [storage_path('app'), storage_path('framework'), storage_path('logs'), base_path('bootstrap/cache')];
        $bad = [];

        foreach ($paths as $path) {
            if (! is_dir($path) || ! is_writable($path)) {
                $bad[] = ltrim(str_replace(str_replace('\\', '/', base_path()), '', str_replace('\\', '/', $path)), '/');
            }
        }

        return $bad === []
            ? Check::pass('writable_paths', 'storage and bootstrap/cache are writable', count($paths).' folders')
            : Check::fail('writable_paths', 'storage and bootstrap/cache are writable', 'Missing or not writable: '.implode(', ', $bad).'. Fix the folder permissions for the PHP user.');
    }

    public function viteManifest(): Check
    {
        return is_file(public_path('build/manifest.json'))
            ? Check::pass('vite_manifest', 'public/build/manifest.json exists', 'present')
            : Check::fail('vite_manifest', 'public/build/manifest.json exists', 'The compiled assets are missing: run `npm run build` locally and upload public/build (there is no Node on the server).');
    }

    public function companyTenant(): Check
    {
        $label = 'A company has a tenant id';

        if (! $this->databaseIsUp()) {
            return Check::fail('company_tenant', $label, 'Database unavailable.');
        }

        $count = Company::query()->whereNotNull('tenant_id')->count();

        return $count > 0
            ? Check::pass('company_tenant', $label, $count.' of '.Company::query()->count().' companies on the allow-list')
            : Check::fail('company_tenant', $label, 'No company has a tenant id, so nobody can sign in. Run `php artisan companies:set-tenant <slug> <tenant-guid>`.');
    }

    public function adminSignin(): Check
    {
        $label = 'An Admin can sign in right now';

        if (! $this->databaseIsUp()) {
            return Check::fail('admin_signin', $label, 'Database unavailable.');
        }

        // The same condition EnsureIdentityIsValid applies to a session: an identity of the user whose tenant is the (non-null)
        // tenant of its own company. A plain read, no locks.
        $signable = User::query()
            ->where('role', UserRole::Admin->value)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('identities')
                ->join('companies', 'companies.id', '=', 'identities.company_id')
                ->whereColumn('identities.user_id', 'users.id')
                ->whereNotNull('companies.tenant_id')
                ->whereColumn('companies.tenant_id', 'identities.tenant_id'))
            ->count();

        return $signable > 0
            ? Check::pass('admin_signin', $label, $signable.' Admin(s) with a valid identity')
            : Check::fail('admin_signin', $label, 'No Admin has an identity that would pass the session check. Run `php artisan users:create-admin` and `identities:approve`, and set the tenant of the company.');
    }

    public function graphMail(): Check
    {
        $label = 'Graph mail settings are complete';

        if (config('graph.enabled') !== true) {
            return Check::pass('graph_mail', $label, 'GRAPH_MAIL_ENABLED is off: nothing is sent, messages wait in the outbox.');
        }

        $missing = [];
        foreach (['tenant_id' => 'GRAPH_TENANT_ID', 'client_id' => 'GRAPH_CLIENT_ID', 'client_secret' => 'GRAPH_CLIENT_SECRET', 'mailbox' => 'MAIL_GRAPH_MAILBOX'] as $key => $env) {
            if (trim((string) config("graph.$key")) === '') {
                $missing[] = $env;
            }
        }

        return $missing === []
            ? Check::pass('graph_mail', $label, 'enabled, all four settings are set')
            : Check::fail('graph_mail', $label, 'GRAPH_MAIL_ENABLED is on but not set: '.implode(', ', $missing).'.');
    }

    public function graphInbound(): Check
    {
        $label = 'Reply reading (GRAPH_INBOUND_ENABLED) is off or checked';

        if (config('graph.inbound.enabled') !== true) {
            return Check::pass('graph_inbound', $label, 'off');
        }

        return Check::warn('graph_inbound', $label, 'GRAPH_INBOUND_ENABLED is TRUE. Nothing here has run against real Exchange Online: go through every item of "Before enabling in production" in the '.self::README.' and run the manual test plan first. Every ignored message is final.');
    }

    public function auditTrigger(): Check
    {
        $label = 'audit_log is append-only in the database';
        $exists = app(AuditTriggers::class)->exists();

        return match ($exists) {
            true => Check::pass('audit_trigger', $label, 'both triggers present'),
            false => Check::warn('audit_trigger', $label, 'The append-only triggers on audit_log are missing (the host may lack the TRIGGER privilege). The model still refuses changes, the database does not. See '.self::README.', "Append-only audit log in the database".'),
            null => Check::warn('audit_trigger', $label, 'Could not tell whether the triggers exist (unsupported driver or unreadable catalog). See '.self::README.'.'),
        };
    }

    public function timezone(): Check
    {
        $zone = (string) config('app.timezone');

        return $zone === 'America/Bogota'
            ? Check::pass('timezone', 'Timezone is America/Bogota', $zone)
            : Check::fail('timezone', 'Timezone is America/Bogota', 'The app timezone is "'.$zone.'": times on screen and the digest hour would be wrong. Set it in config/app.php.');
    }

    public function trustedProxies(): Check
    {
        $label = 'TRUSTED_PROXIES is sound';
        $setting = (string) config('security.trusted_proxies');
        $invalid = TrustedProxies::invalid($setting);

        if ($invalid !== []) {
            return Check::warn('trusted_proxies', $label, 'Ignored entries (not an IP, a CIDR range or *): '.implode(', ', $invalid).'.');
        }

        $broad = TrustedProxies::broad($setting);

        if ($broad !== []) {
            return Check::warn('trusted_proxies', $label, 'Too broad: '.implode(', ', $broad).' trusts whichever address calls (an IPv4 prefix shorter than /8 or an IPv6 prefix shorter than /16). That is right only when the app can be reached through your proxy alone; otherwise a visitor can choose their own IP and dodge the sign-in throttle.');
        }

        $parsed = TrustedProxies::parse($setting);

        return match (true) {
            $parsed === '*' => Check::warn('trusted_proxies', $label, 'TRUSTED_PROXIES=* trusts whichever address calls. That is right only when the app can be reached through your proxy alone; otherwise a visitor can choose their own IP and dodge the sign-in throttle.'),
            $parsed === [] => Check::pass('trusted_proxies', $label, 'none trusted (the client IP is the connecting address)'),
            default => Check::pass('trusted_proxies', $label, count($parsed).' proxy entries'),
        };
    }

    public function hsts(): Check
    {
        $label = 'HSTS is on';

        if (config('security.hsts.enabled') !== true || (int) config('security.hsts.max_age') <= 0) {
            return Check::warn('hsts', $label, 'HSTS is off (SECURITY_HSTS_ENABLED=false or SECURITY_HSTS_MAX_AGE=0): browsers would not be told to insist on https. Turn it on once the whole host answers https; see '.self::README.'.');
        }

        return Check::pass('hsts', $label, 'max-age='.(int) config('security.hsts.max_age'));
    }

    private string $databaseError = 'unknown error';

    /** Connects once per run; later checks reuse the answer. */
    /**
     * PHP must accept the biggest picture of a correction (5 MB) plus the rest of the form: `upload_max_filesize` and
     * `post_max_size` of at least 6 MB. Many hosts ship 2M, which would refuse every picture. A WARN, never a FAIL: the
     * rest of the app works without pictures. A `post_max_size` of 0 or -1 is unlimited.
     */
    public function uploadLimits(): Check
    {
        $label = 'PHP accepts uploads of 6 MB or more';
        $need = CorrectionImageStore::MAX_BYTES + 1024 * 1024;
        $upload = $this->iniBytes('upload_max_filesize');
        $post = $this->iniBytes('post_max_size');
        $shown = 'upload_max_filesize is '.$this->iniShown('upload_max_filesize').' and post_max_size is '.$this->iniShown('post_max_size');

        $uploadFits = $upload !== null && $upload >= $need;
        $postFits = $post !== null && ($post <= 0 || $post >= $need);

        return $uploadFits && $postFits
            ? Check::pass('upload_limits', $label, $shown)
            : Check::warn('upload_limits', $label, $shown.'. A 5 MB picture needs both at 6M or more: raise them in cPanel, MultiPHP INI Editor. Until then pictures bigger than the limit are refused.');
    }

    /** A PHP size setting in bytes ("2M", "6144K", "1G", "8388608"); null when unreadable or not a size. */
    private function iniBytes(string $name): ?int
    {
        $value = ($this->iniReader)($name);

        if (! is_string($value) || ! preg_match('/^\s*(-?\d+)\s*([kmg]?)b?\s*$/i', $value, $m)) {
            return null;
        }

        $multiplier = ['' => 1, 'k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3][strtolower($m[2])];

        return (int) $m[1] * $multiplier;
    }

    private function iniShown(string $name): string
    {
        $value = ($this->iniReader)($name);

        return is_string($value) && $value !== '' ? $value : 'unknown';
    }

    private function databaseIsUp(): bool
    {
        if ($this->databaseUp === null) {
            try {
                DB::connection()->getPdo();
                $this->databaseUp = true;
            } catch (Throwable $e) {
                // The class only: the message can hold the host, the user name or a path.
                $this->databaseError = $e::class;
                $this->databaseUp = false;
            }
        }

        return $this->databaseUp;
    }

    private function isLocalHost(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]', '0.0.0.0'], true)
            || str_ends_with($host, '.localhost') || str_ends_with($host, '.test') || str_ends_with($host, '.local');
    }

    private function guard(string $id, Closure $check): Check
    {
        try {
            return $check();
        } catch (Throwable $e) {
            return Check::fail($id, $id, 'The check itself failed ('.$e::class.').');
        }
    }
}
