<?php

namespace Tests\Feature\Console;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Identity;
use App\Models\User;
use App\Support\Hardening\AuditTriggers;
use App\Support\Preflight\Check;
use App\Support\Preflight\Preflight;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Feature\Concerns\WithoutAuditTriggers;
use Tests\TestCase;

/**
 * `php artisan app:preflight`: read-only production readiness checks, PASS / WARN / FAIL per line, a non-zero exit on
 * any FAIL and never a secret on the screen. Each check is a method of Preflight, so it is tested on its own.
 */
class AppPreflightTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use WithoutAuditTriggers;

    private const SECRET = 'S3CR3T-MARKER-9f2c1d';

    private const TENANT = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        $this->makeProductionLike();
        // The machine running the tests has its own php.ini: every run reads generous upload limits unless a test says otherwise.
        $this->app->bind(Preflight::class, fn () => new Preflight(null, fn (string $name) => '64M'));
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    /** A configuration and database in which every check passes. */
    private function makeProductionLike(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://tracker.example.com',
            'session.secure' => true,
            'session.driver' => 'file',
            'cache.default' => 'file',
            'queue.default' => 'database',
            'microsoft.client_id' => 'client-id-value',
            'microsoft.client_secret' => self::SECRET,
            'microsoft.redirect_uri' => 'https://tracker.example.com/auth/microsoft/callback',
            'graph.enabled' => false,
            'graph.inbound.enabled' => false,
            'security.trusted_proxies' => null,
        ]);

        $company = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => self::TENANT]);
        $admin = User::factory()->for($company)->create(['role' => UserRole::Admin]);
        Identity::factory()->create(['user_id' => $admin->id, 'company_id' => $company->id, 'tenant_id' => self::TENANT]);
    }

    /** @return array<string, Check> by id */
    private function checks(?Preflight $preflight = null): array
    {
        $byId = [];
        foreach (($preflight ?? new Preflight(null, fn (string $name) => '64M'))->run() as $check) {
            $byId[$check->id] = $check;
        }

        return $byId;
    }

    private function statusOf(string $id, ?Preflight $preflight = null): string
    {
        return $this->checks($preflight)[$id]->status;
    }

    public function test_a_production_like_setup_passes_every_check(): void
    {
        $checks = $this->checks();

        foreach ($checks as $check) {
            $this->assertSame(Check::PASS, $check->status, "{$check->id}: {$check->detail}");
        }
        $this->assertEqualsCanonicalizing([
            'environment', 'debug', 'app_key', 'app_url', 'session_cookie', 'microsoft_credentials', 'microsoft_redirect', 'database',
            'migrations', 'queue', 'session_driver', 'cache_store', 'writable_paths', 'vite_manifest', 'company_tenant', 'admin_signin',
            'graph_mail', 'graph_inbound', 'audit_trigger', 'timezone', 'trusted_proxies', 'hsts', 'upload_limits',
        ], array_keys($checks));
    }

    public function test_environment_and_debug(): void
    {
        config(['app.env' => 'local']);
        $this->assertSame(Check::FAIL, $this->statusOf('environment'));
        config(['app.env' => 'production', 'app.debug' => true]);
        $this->assertSame(Check::FAIL, $this->statusOf('debug'));
        config(['app.debug' => null]);
        $this->assertSame(Check::FAIL, $this->statusOf('debug'), 'Only an explicit false passes.');
    }

    public function test_app_key(): void
    {
        config(['app.key' => null]);
        $this->assertSame(Check::FAIL, $this->statusOf('app_key'));
        config(['app.key' => '']);
        $this->assertSame(Check::FAIL, $this->statusOf('app_key'));
        config(['app.key' => 'base64:'.base64_encode('too short')]);
        $this->assertSame(Check::FAIL, $this->statusOf('app_key'), 'A key of the wrong length cannot encrypt.');
        config(['app.key' => 'not-base64-and-short']);
        $this->assertSame(Check::FAIL, $this->statusOf('app_key'));
    }

    public function test_app_url_must_be_https_and_not_local(): void
    {
        foreach (['http://tracker.example.com', 'http://localhost', 'https://localhost', 'https://127.0.0.1', 'https://app.test', '', 'tracker.example.com'] as $url) {
            config(['app.url' => $url]);
            $this->assertSame(Check::FAIL, $this->statusOf('app_url'), $url);
        }
    }

    public function test_the_session_cookie_must_be_secure_for_an_https_site(): void
    {
        config(['session.secure' => false]);
        $this->assertSame(Check::FAIL, $this->statusOf('session_cookie'));
        config(['session.secure' => null]);
        $this->assertSame(Check::FAIL, $this->statusOf('session_cookie'));
    }

    public function test_microsoft_settings_must_be_set_and_the_redirect_must_match_the_app_host(): void
    {
        foreach (['client_id', 'client_secret', 'redirect_uri'] as $key) {
            $previous = config("microsoft.$key");
            config(["microsoft.$key" => '']);
            $this->assertSame(Check::FAIL, $this->statusOf('microsoft_credentials'), $key);
            $this->assertStringContainsString('MICROSOFT_'.strtoupper($key), $this->checks()['microsoft_credentials']->detail);
            config(["microsoft.$key" => $previous]);
        }

        config(['microsoft.redirect_uri' => 'http://tracker.example.com/auth/microsoft/callback']);
        $this->assertSame(Check::FAIL, $this->statusOf('microsoft_redirect'), 'http redirect');

        config(['microsoft.redirect_uri' => 'https://other.example.com/auth/microsoft/callback']);
        $this->assertSame(Check::FAIL, $this->statusOf('microsoft_redirect'), 'another host');

        config(['microsoft.redirect_uri' => 'https://TRACKER.example.com/auth/microsoft/callback']);
        $this->assertSame(Check::PASS, $this->statusOf('microsoft_redirect'), 'host names compare case-insensitively');

        config(['microsoft.redirect_uri' => '']);
        $this->assertSame(Check::FAIL, $this->statusOf('microsoft_redirect'));
    }

    public function test_the_microsoft_redirect_path_must_be_the_real_callback_route(): void
    {
        $this->assertSame('/auth/microsoft/callback', route('auth.microsoft.callback', [], false), 'The expectation below follows the route.');

        foreach (['https://tracker.example.com/', 'https://tracker.example.com', 'https://tracker.example.com/auth/microsoft/redirect', 'https://tracker.example.com/callback', 'https://tracker.example.com/auth/microsoft/callback/'] as $uri) {
            config(['microsoft.redirect_uri' => $uri]);
            $check = $this->checks()['microsoft_redirect'];
            $this->assertSame(Check::FAIL, $check->status, $uri);
            $this->assertStringContainsString('/auth/microsoft/callback', $check->detail, 'The message names the path the app serves.');
        }

        config(['microsoft.redirect_uri' => 'https://tracker.example.com/auth/microsoft/callback']);
        $this->assertSame(Check::PASS, $this->statusOf('microsoft_redirect'));
    }

    public function test_database_and_migrations(): void
    {
        $this->assertSame(Check::PASS, $this->statusOf('database'));

        DB::table('migrations')->where('migration', 'like', '%create_settings_table')->delete();
        $check = $this->checks()['migrations'];
        $this->assertSame(Check::FAIL, $check->status);
        $this->assertStringContainsString('create_settings_table', $check->detail);
        $this->assertStringContainsString('1 pending', $check->detail);
    }

    public function test_a_missing_migrations_table_fails_without_throwing(): void
    {
        Schema::drop('migrations');

        $check = $this->checks()['migrations'];

        $this->assertSame(Check::FAIL, $check->status);
        $this->assertStringContainsString('migrations table', $check->detail);
    }

    public function test_an_unreachable_database_fails_the_database_checks_without_throwing_or_leaking(): void
    {
        config([
            'database.connections.broken' => ['driver' => 'sqlite', 'database' => base_path('no/such/dir/x.sqlite'), 'prefix' => '', 'foreign_key_constraints' => true],
            'database.default' => 'broken',
        ]);
        DB::purge('broken');

        try {
            $checks = $this->checks();
        } finally {
            config(['database.default' => 'sqlite']);
        }

        foreach (['database', 'migrations', 'company_tenant', 'admin_signin'] as $id) {
            $this->assertSame(Check::FAIL, $checks[$id]->status, $id);
        }
        $this->assertSame(Check::WARN, $checks['audit_trigger']->status, 'Unknown presence is a warning, not a pass.');
        $this->assertStringNotContainsString('no/such/dir', $checks['database']->detail, 'Only the exception class is shown.');
    }

    public function test_queue_connection(): void
    {
        config(['queue.default' => 'sync']);
        $this->assertSame(Check::WARN, $this->statusOf('queue'));
        config(['queue.default' => 'redis']);
        $this->assertSame(Check::WARN, $this->statusOf('queue'));
        config(['queue.default' => 'null']);
        $this->assertSame(Check::FAIL, $this->statusOf('queue'), 'The null driver drops every job.');
    }

    public function test_session_and_cache_must_not_be_the_array_driver(): void
    {
        config(['session.driver' => 'array']);
        $this->assertSame(Check::FAIL, $this->statusOf('session_driver'));
        config(['cache.default' => 'array']);
        $this->assertSame(Check::FAIL, $this->statusOf('cache_store'));
        config(['session.driver' => 'database', 'cache.default' => 'database']);
        $this->assertSame(Check::PASS, $this->statusOf('session_driver'));
        $this->assertSame(Check::PASS, $this->statusOf('cache_store'));
    }

    public function test_the_null_session_driver_fails_because_no_session_would_persist(): void
    {
        config(['session.driver' => 'null']);

        $check = $this->checks()['session_driver'];

        $this->assertSame(Check::FAIL, $check->status);
        $this->assertStringContainsString('SESSION_DRIVER', $check->label);
    }

    public function test_the_cache_store_is_resolved_not_just_compared_as_a_string(): void
    {
        config(['cache.stores.fake_array' => ['driver' => 'array']]);
        config(['cache.default' => 'fake_array']);
        $this->assertSame(Check::FAIL, $this->statusOf('cache_store'), 'A store named otherwise but backed by the array driver forgets everything.');

        config(['cache.stores.fake_null' => ['driver' => 'null']]);
        config(['cache.default' => 'fake_null']);
        $this->assertSame(Check::FAIL, $this->statusOf('cache_store'), 'The null store stores nothing.');

        config(['cache.default' => 'file']);
        $this->assertSame(Check::PASS, $this->statusOf('cache_store'));
    }

    public function test_an_undefined_cache_store_fails_showing_only_the_exception_class(): void
    {
        config(['cache.default' => 'typo-S3CR3T-MARKER-9f2c1d']);

        $check = $this->checks()['cache_store'];

        $this->assertSame(Check::FAIL, $check->status);
        $this->assertStringContainsString('InvalidArgumentException', $check->detail);
        $this->assertStringNotContainsString('S3CR3T', $check->detail, 'The exception message (and the configured name) never reaches the screen.');
        $this->assertStringNotContainsString('is not defined', $check->detail);
    }

    public function test_a_store_that_cannot_be_built_fails_with_the_class_only(): void
    {
        config(['cache.stores.broken' => ['driver' => 'no-such-driver-S3CR3T']]);
        config(['cache.default' => 'broken']);

        $check = $this->checks()['cache_store'];

        $this->assertSame(Check::FAIL, $check->status);
        $this->assertStringNotContainsString('S3CR3T', $check->detail);
    }

    public function test_hsts_is_a_warning_when_off_or_zero(): void
    {
        $this->assertSame(Check::PASS, $this->statusOf('hsts'));

        config(['security.hsts.enabled' => false]);
        $check = $this->checks()['hsts'];
        $this->assertSame(Check::WARN, $check->status);
        $this->assertStringContainsString('HSTS is off', $check->detail);

        config(['security.hsts.enabled' => true, 'security.hsts.max_age' => 0]);
        $this->assertSame(Check::WARN, $this->statusOf('hsts'));

        config(['security.hsts.max_age' => 31536000]);
        $this->assertSame(Check::PASS, $this->statusOf('hsts'));
    }

    public function test_writable_paths(): void
    {
        $missing = new Preflight([storage_path('framework'), base_path('does/not/exist')]);
        $check = $this->checks($missing)['writable_paths'];

        $this->assertSame(Check::FAIL, $check->status);
        $this->assertStringContainsString('does/not/exist', str_replace('\\', '/', $check->detail));
        $this->assertStringNotContainsString(storage_path('framework'), $check->detail, 'Paths that are fine are not listed.');
    }

    public function test_the_vite_manifest_must_exist(): void
    {
        $this->app->usePublicPath(sys_get_temp_dir().'/tracker-apps-no-build-'.uniqid());

        $this->assertSame(Check::FAIL, $this->statusOf('vite_manifest'));
    }

    public function test_a_company_needs_a_tenant_id(): void
    {
        Company::query()->update(['tenant_id' => null]);

        $this->assertSame(Check::FAIL, $this->statusOf('company_tenant'));
    }

    public function test_an_admin_must_be_able_to_sign_in_right_now(): void
    {
        // The identity belongs to another tenant than its company's: the session check would refuse it.
        Identity::query()->update(['tenant_id' => '22222222-2222-4222-8222-222222222222']);
        $this->assertSame(Check::FAIL, $this->statusOf('admin_signin'));

        Identity::query()->update(['tenant_id' => self::TENANT]);
        $this->assertSame(Check::PASS, $this->statusOf('admin_signin'));

        User::query()->update(['role' => UserRole::Gerencia]);
        $this->assertSame(Check::FAIL, $this->statusOf('admin_signin'), 'Only an Admin counts.');

        User::query()->update(['role' => UserRole::Admin]);
        Company::query()->update(['tenant_id' => null]);
        $this->assertSame(Check::FAIL, $this->statusOf('admin_signin'), 'A company off the allow-list refuses its identities.');
    }

    public function test_graph_mail_settings_are_checked_only_when_sending_is_on(): void
    {
        config(['graph.enabled' => false, 'graph.tenant_id' => null, 'graph.client_id' => null, 'graph.client_secret' => null, 'graph.mailbox' => null]);
        $this->assertSame(Check::PASS, $this->statusOf('graph_mail'));
        $this->assertStringContainsString('off', $this->checks()['graph_mail']->detail);

        config(['graph.enabled' => true]);
        $check = $this->checks()['graph_mail'];
        $this->assertSame(Check::FAIL, $check->status);
        foreach (['GRAPH_TENANT_ID', 'GRAPH_CLIENT_ID', 'GRAPH_CLIENT_SECRET', 'MAIL_GRAPH_MAILBOX'] as $key) {
            $this->assertStringContainsString($key, $check->detail);
        }

        config(['graph.tenant_id' => self::TENANT, 'graph.client_id' => 'id', 'graph.client_secret' => self::SECRET, 'graph.mailbox' => 'apps@segurex.example']);
        $this->assertSame(Check::PASS, $this->statusOf('graph_mail'));
    }

    public function test_enabling_the_inbound_poller_is_a_loud_warning_pointing_to_the_checklist(): void
    {
        config(['graph.inbound.enabled' => true]);

        $check = $this->checks()['graph_inbound'];

        $this->assertSame(Check::WARN, $check->status);
        $this->assertStringContainsString('Before enabling in production', $check->detail);
        $this->assertStringContainsString('README', $check->detail);
        $this->assertStringContainsString('GRAPH_INBOUND_ENABLED', $check->detail);
    }

    public function test_the_audit_trigger_is_a_warning_when_absent(): void
    {
        $this->withoutAuditTriggers();

        $check = $this->checks()['audit_trigger'];

        $this->assertSame(Check::WARN, $check->status);
        $this->assertStringContainsString('append-only', $check->detail);
        $this->assertStringContainsString('README', $check->detail);

        app(AuditTriggers::class)->install();
        $this->assertSame(Check::PASS, $this->statusOf('audit_trigger'));
    }

    public function test_the_timezone_must_be_bogota(): void
    {
        config(['app.timezone' => 'UTC']);

        $this->assertSame(Check::FAIL, $this->statusOf('timezone'));
    }

    /**
     * What PHP reports for `upload_max_filesize` and `post_max_size`, and what the check says about it.
     *
     * @return array<string, array{0: string|false, 1: string|false, 2: string}>
     */
    public static function uploadLimits(): array
    {
        return [
            'both generous' => ['64M', '64M', Check::PASS],
            'exactly 6 MB' => ['6M', '6M', Check::PASS],
            '6 MB written in KB' => ['6144K', '8M', Check::PASS],
            'in gigabytes' => ['1G', '2G', Check::PASS],
            'unlimited post size' => ['8M', '0', Check::PASS],
            'unlimited post size, as -1' => ['8M', '-1', Check::PASS],
            'the common 2M default' => ['2M', '8M', Check::WARN],
            'upload too small' => ['5M', '64M', Check::WARN],
            'post too small' => ['64M', '5M', Check::WARN],
            'bytes, too small' => ['1048576', '8388608', Check::WARN],
            'not a size' => ['lots', '8M', Check::WARN],
            'unreadable' => [false, '8M', Check::WARN],
        ];
    }

    #[DataProvider('uploadLimits')]
    public function test_the_upload_limits_must_fit_a_5_mb_picture(string|false $upload, string|false $post, string $expected): void
    {
        $preflight = new Preflight(null, fn (string $name) => $name === 'upload_max_filesize' ? $upload : $post);
        $check = $this->checks($preflight)['upload_limits'];

        $this->assertSame($expected, $check->status, $check->detail);
        if ($expected === Check::WARN) {
            $this->assertStringContainsString('upload_max_filesize', $check->detail);
            $this->assertStringContainsString('post_max_size', $check->detail);
            $this->assertStringContainsString('6M', $check->detail);
        }
    }

    public function test_the_upload_limits_of_this_php_are_read_when_nothing_is_injected(): void
    {
        $this->assertContains((new Preflight)->uploadLimits()->status, [Check::PASS, Check::WARN], 'never a FAIL: it is advice');
    }

    public function test_trusted_proxies(): void
    {
        config(['security.trusted_proxies' => '10.0.0.0/24, 192.168.1.1']);
        $this->assertSame(Check::PASS, $this->statusOf('trusted_proxies'));

        config(['security.trusted_proxies' => '10.0.0.1, not-an-ip']);
        $check = $this->checks()['trusted_proxies'];
        $this->assertSame(Check::WARN, $check->status);
        $this->assertStringContainsString('not-an-ip', $check->detail);

        config(['security.trusted_proxies' => '*']);
        $this->assertSame(Check::WARN, $this->statusOf('trusted_proxies'), 'Trusting every caller is only right behind your own proxy.');
    }

    public function test_trusted_proxies_that_trust_nearly_everyone_are_a_warning(): void
    {
        foreach (['0.0.0.0/0', '::/0', '10.0.0.1, 0.0.0.0/0', '128.0.0.0/1', '8.0.0.0/7', '::/15', '2001::/8'] as $setting) {
            config(['security.trusted_proxies' => $setting]);
            $check = $this->checks()['trusted_proxies'];
            $this->assertSame(Check::WARN, $check->status, $setting);
            $this->assertStringContainsString('trusts whichever address calls', $check->detail, $setting);
        }

        foreach (['10.0.0.0/8', '::/16', 'fd00::/16', '10.0.0.1', '192.168.0.0/24', '2001:db8::1', '::1'] as $setting) {
            config(['security.trusted_proxies' => $setting]);
            $this->assertSame(Check::PASS, $this->statusOf('trusted_proxies'), $setting);
        }
    }

    // --- the command ---------------------------------------------------------------------------------

    public function test_the_command_prints_one_line_per_check_and_exits_zero_when_nothing_fails(): void
    {
        config(['graph.inbound.enabled' => true]);

        $exit = Artisan::call('app:preflight');
        $output = Artisan::output();

        $this->assertSame(0, $exit, 'Warnings do not fail the command.');
        $this->assertMatchesRegularExpression('/^PASS\s+environment\b/m', $output);
        $this->assertMatchesRegularExpression('/^WARN\s+graph_inbound\b/m', $output);
        $this->assertStringNotContainsString('FAIL', $output);
        $this->assertStringContainsString('22 passed, 1 warning, 0 failed', $output);
    }

    public function test_the_command_exits_non_zero_when_any_check_fails(): void
    {
        config(['app.debug' => true]);

        $exit = Artisan::call('app:preflight');

        $this->assertSame(1, $exit);
        $this->assertMatchesRegularExpression('/^FAIL\s+debug\b/m', Artisan::output());
    }

    public function test_json_output_has_a_stable_shape(): void
    {
        config(['app.debug' => true, 'queue.default' => 'sync']);

        $exit = Artisan::call('app:preflight', ['--json' => true]);
        $json = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit);
        $this->assertSame(['ok', 'counts', 'checks'], array_keys($json));
        $this->assertFalse($json['ok']);
        $this->assertSame(['pass' => 21, 'warn' => 1, 'fail' => 1], $json['counts']);
        $this->assertCount(23, $json['checks']);
        $this->assertSame(['id', 'status', 'label', 'detail'], array_keys($json['checks'][0]));
        $debug = collect($json['checks'])->firstWhere('id', 'debug');
        $this->assertSame('fail', $debug['status']);
    }

    public function test_no_secret_value_reaches_the_screen_in_either_format(): void
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('K', 32)),
            'microsoft.client_secret' => self::SECRET,
            'graph.enabled' => true, 'graph.client_secret' => self::SECRET, 'graph.client_id' => 'GRAPH-CLIENT-ID-VALUE',
            'graph.tenant_id' => self::TENANT, 'graph.mailbox' => 'servicio@segurex.example',
            'microsoft.client_id' => 'MS-CLIENT-ID-VALUE',
            'database.connections.sqlite.password' => self::SECRET,
        ]);

        foreach ([[], ['--json' => true]] as $options) {
            Artisan::call('app:preflight', $options);
            $output = Artisan::output();

            foreach ([self::SECRET, base64_encode(str_repeat('K', 32)), 'GRAPH-CLIENT-ID-VALUE', 'MS-CLIENT-ID-VALUE', self::TENANT, 'servicio@segurex.example'] as $value) {
                $this->assertStringNotContainsString($value, $output, 'A configured value was printed.');
            }
        }
    }

    public function test_it_changes_nothing(): void
    {
        $before = [Company::query()->count(), User::query()->count(), Identity::query()->count(), DB::table('migrations')->count()];

        Artisan::call('app:preflight');

        $this->assertSame($before, [Company::query()->count(), User::query()->count(), Identity::query()->count(), DB::table('migrations')->count()]);
    }
}
