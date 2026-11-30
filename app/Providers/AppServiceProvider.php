<?php

namespace App\Providers;

use App\Auth\Microsoft\MicrosoftJwks;
use App\Auth\Microsoft\MicrosoftOidcClient;
use App\Enums\UserRole;
use App\Mail\Graph\GraphInboxReader;
use App\Mail\Graph\GraphMailClient;
use App\Models\User;
use App\Support\GestionIa\Owner;
use App\Support\GestionIa\PanelViewer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The framework registers GET and PUT /storage/{path} for a local disk with `serve` on, outside the web middleware
        // group (no throttle, no session). The app stores and serves no files, so the routes are switched off. This runs
        // before the filesystem provider reads the setting (every register() precedes every boot()).
        config(['filesystems.disks.local.serve' => false]);

        // Not singletons: config is read when resolved, so a changed
        // app registration (or a test override) is always honoured.
        $this->app->bind(MicrosoftJwks::class, fn () => new MicrosoftJwks(config('microsoft')));
        $this->app->bind(MicrosoftOidcClient::class, fn ($app) => new MicrosoftOidcClient(
            config('microsoft'),
            $app->make(MicrosoftJwks::class),
        ));
        $this->app->bind(GraphMailClient::class, fn () => new GraphMailClient(config('graph')));
        $this->app->bind(GraphInboxReader::class, fn () => new GraphInboxReader(config('graph')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // `<script @nonce>` prints `nonce="…"` with this request's Content-Security-Policy nonce (see SecurityHeaders).
        Blade::directive('nonce', fn () => '<?php echo \'nonce="\'.e(\\App\\Support\\Hardening\\CspNonce::current()).\'"\'; ?>');

        // Admin screens (T9). TrackedAppPolicy is auto-discovered by name.
        Gate::define('administer', fn (User $user) => $user->isAdmin());

        // Gestión IA (G1): Admin and Gerencia see the deliveries; only Admin sees the technical report and manages the
        // project roles and their people. Role members get their own access in G2.
        Gate::define('view-gestion-ia', fn (User $user) => $user->hasRole(UserRole::Admin, UserRole::Gerencia));
        Gate::define('manage-gestion-ia', fn (User $user) => $user->isAdmin());
        // G4b: «Mis pendientes» belongs to ONE account, the owner set by `gestion-ia:owner`, while it is an Admin. Other
        // Admins are denied too; the routes answer 404 (EnsureGestionIaOwner), never 403.
        Gate::define('own-gestion-ia-tasks', fn (User $user) => Owner::is($user));

        // Own bucket for posting comments: 20 a minute per signed-in user, not shared
        // with any other throttled route (the key is namespaced by the limiter name).
        // Creating and editing apps: 60 a minute per signed-in user, also its own bucket.
        RateLimiter::for('app-writes', fn (Request $request) => Limit::perMinute(60)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Administration writes (link, reject, unlink, tenant): 30 a minute per admin, own bucket.
        RateLimiter::for('admin-writes', fn (Request $request) => Limit::perMinute(30)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('comments', fn (Request $request) => Limit::perMinute(20)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Gestión IA panel (G2): verifications, 30 a minute per person (user, or the member-only session's e-mail, else the
        // address); the framed panel's session poll, 60 a minute per session. Own buckets.
        RateLimiter::for('gestion-ia-panel', fn (Request $request) => Limit::perMinute(30)->by(self::panelKey($request)));
        RateLimiter::for('gestion-ia-panel-status', fn (Request $request) => Limit::perMinute(60)->by(self::panelKey($request)));
        // G3: filing a request, 5 a minute and 30 an hour per person, own bucket (each may store a 5 MB screenshot).
        RateLimiter::for('gestion-ia-requests', fn (Request $request) => [
            Limit::perMinute(5)->by('minute:'.self::panelKey($request)),
            Limit::perHour(30)->by('hour:'.self::panelKey($request)),
        ]);
    }

    private static function panelKey(Request $request): string
    {
        $member = $request->hasSession() ? $request->session()->get(PanelViewer::SESSION_KEY) : null;
        $email = is_array($member) && is_string($member['email'] ?? null) ? $member['email'] : null;

        return (string) ($request->user()?->getAuthIdentifier() ?? ($email !== null ? 'member:'.$email : $request->ip()));
    }
}
