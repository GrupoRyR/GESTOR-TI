<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * The global security headers: a Content-Security-Policy with a per-request nonce, the fixed hardening headers on
 * EVERY response (pages, error pages, redirects), HSTS only on secure production requests and no-store on
 * everything that belongs to a session or to the sign-in flow.
 */
class SecurityHeadersTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    /** @return array<string, string> the directives of the CSP header, by name */
    private function csp(TestResponse $response): array
    {
        $header = $response->headers->get('Content-Security-Policy');
        $this->assertNotNull($header, 'The Content-Security-Policy header is missing.');

        $directives = [];
        foreach (array_filter(array_map('trim', explode(';', $header))) as $directive) {
            [$name, $value] = array_pad(explode(' ', $directive, 2), 2, '');
            $directives[$name] = $value;
        }

        return $directives;
    }

    private function nonceOf(TestResponse $response): string
    {
        $this->assertSame(1, preg_match("/'nonce-([A-Za-z0-9]{32})'/", $this->csp($response)['script-src'] ?? '', $match), 'No 128-bit nonce in script-src.');

        return $match[1];
    }

    private function assertFixedHeaders(TestResponse $response, string $where): void
    {
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');

        $permissions = (string) $response->headers->get('Permissions-Policy');
        foreach (['camera', 'microphone', 'geolocation', 'payment', 'usb'] as $feature) {
            $this->assertStringContainsString($feature.'=()', $permissions, "Permissions-Policy must deny {$feature} ({$where}).");
        }

        $csp = $this->csp($response);
        foreach (['default-src' => "'self'", 'style-src' => "'self'", 'img-src' => "'self' data:", 'font-src' => "'self'", 'connect-src' => "'self'", 'object-src' => "'none'", 'base-uri' => "'self'", 'frame-ancestors' => "'none'", 'form-action' => "'self'"] as $name => $value) {
            $this->assertSame($value, $csp[$name] ?? null, "CSP {$name} ({$where}).");
        }
        $this->assertMatchesRegularExpression("/^'self' 'nonce-[A-Za-z0-9]{32}'$/", $csp['script-src'] ?? '', "CSP script-src ({$where}).");
        $this->assertStringNotContainsString('unsafe-', (string) $response->headers->get('Content-Security-Policy'), "No unsafe-* source is allowed ({$where}).");
    }

    public function test_the_login_page_carries_every_header(): void
    {
        $response = $this->get('/login')->assertOk();

        $this->assertFixedHeaders($response, '/login');
    }

    public function test_a_signed_in_page_carries_every_header_and_is_never_cached(): void
    {
        $this->signIn(User::factory()->create(['role' => UserRole::Reader]));

        $response = $this->get('/')->assertOk();

        $this->assertFixedHeaders($response, '/');
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function test_a_403_page_carries_every_header(): void
    {
        $this->signIn(User::factory()->create(['role' => UserRole::Reader]));

        $response = $this->get('/admin')->assertForbidden();

        $this->assertFixedHeaders($response, '403');
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function test_a_404_page_carries_every_header(): void
    {
        $this->assertFixedHeaders($this->get('/no-such-page')->assertNotFound(), '404');
    }

    public function test_a_404_for_a_browser_that_has_a_session_cookie_is_not_cached(): void
    {
        $response = $this->withUnencryptedCookie(config('session.cookie'), 'anything')->get('/no-such-page')->assertNotFound();

        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function test_a_419_page_carries_every_header(): void
    {
        $this->bindEnforcedCsrf();

        $response = $this->actingAs(User::factory()->create())->post('/logout')->assertStatus(419);

        $this->assertFixedHeaders($response, '419');
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function test_a_500_page_carries_every_header(): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->get('/_boom', fn () => throw new RuntimeException('secret detail'));

        $response = $this->get('/_boom')->assertStatus(500);

        $this->assertFixedHeaders($response, '500');
        $this->assertStringNotContainsString('secret detail', $response->getContent());
    }

    public function test_framework_error_pages_are_replaced_by_ours_because_the_stock_ones_have_inline_styles(): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->get('/_unavailable', fn () => abort(503));
        Route::middleware('web')->get('/_boom', fn () => throw new RuntimeException('secret detail'));

        $pages = [
            'Sesión caducada' => fn () => $this->bindEnforcedCsrf() ?? $this->post('/logout'),
            'Error del servidor' => fn () => $this->get('/_boom'),
            'En mantenimiento' => fn () => $this->get('/_unavailable'),
            'No se pudo completar la solicitud' => fn () => $this->get('/logout'),
        ];

        foreach ($pages as $text => $request) {
            $response = $request();
            $html = $response->getContent();

            $this->assertStringContainsString($text, $html);
            $this->assertStringContainsString('g-card', $html, 'The page must use the glass layout.');
            $this->assertStringNotContainsString('<style', $html, "The stock framework page has inline styles ({$text}).");
            $this->assertStringContainsString("<script nonce=\"{$this->nonceOf($response)}\">", $html);
        }
    }

    public function test_the_maintenance_page_carries_every_header_because_the_middleware_is_the_outermost(): void
    {
        $this->app->maintenanceMode()->activate(['retry' => 60]);

        try {
            $response = $this->get('/login')->assertStatus(503);
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }

        $this->assertFixedHeaders($response, 'maintenance');
    }

    public function test_a_5xx_page_does_not_touch_the_session_or_the_account(): void
    {
        $this->signIn(User::factory()->create(['name' => 'Persona Visible']));
        config(['app.debug' => false]);
        Route::middleware('web')->get('/_boom', fn () => throw new RuntimeException('x'));

        $html = $this->get('/_boom')->assertStatus(500)->getContent();

        $this->assertStringNotContainsString('Persona Visible', $html);
        $this->assertStringContainsString('data-brand="neutral"', $html);
    }

    private function bindEnforcedCsrf(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public function test_a_redirect_carries_every_header(): void
    {
        $this->assertFixedHeaders($this->get('/')->assertRedirect('/login'), 'redirect');
    }

    public function test_the_health_route_carries_every_header(): void
    {
        $this->assertFixedHeaders($this->get('/up')->assertOk(), '/up');
    }

    public function test_the_sign_in_flow_and_logout_are_never_cached(): void
    {
        $this->assertSame('no-store, private', $this->get('/login')->headers->get('Cache-Control'));
        $this->assertSame('no-store, private', $this->get('/auth/microsoft/callback')->headers->get('Cache-Control'));
        $this->assertSame('no-store, private', $this->get('/auth/microsoft/redirect')->headers->get('Cache-Control'));

        $logout = $this->actingAs(User::factory()->create())->post('/logout')->assertRedirect(route('login'));
        $this->assertSame('no-store, private', $logout->headers->get('Cache-Control'));
        $this->assertFixedHeaders($logout, 'logout');
        // The headers of the logout controller are untouched.
        $logout->assertHeader('Clear-Site-Data', '"cache", "storage"');
    }

    public function test_the_nonce_is_in_the_header_the_inline_script_and_the_vite_tags(): void
    {
        $response = $this->get('/login')->assertOk();
        $nonce = $this->nonceOf($response);
        $html = $response->getContent();

        $this->assertStringContainsString('<script nonce="'.$nonce.'">(function(){try{var t=localStorage.getItem(\'g-theme\')', $html);
        $this->assertSame(1, preg_match('/<script type="module" src="[^"]*header-test\.js"[^>]*nonce="'.$nonce.'"/', $html), 'The Vite module script must carry the nonce.');
        $this->assertSame(1, preg_match('/<link rel="stylesheet" href="[^"]*app-test\.css"[^>]*nonce="'.$nonce.'"/', $html), 'The Vite stylesheet tag must carry the nonce.');
    }

    public function test_the_nonce_changes_on_every_request(): void
    {
        $nonces = [];
        foreach (range(1, 4) as $_) {
            $response = $this->get('/login')->assertOk();
            $nonces[] = $this->nonceOf($response);
            $this->assertStringContainsString('nonce="'.end($nonces).'"', $response->getContent());
        }

        $this->assertCount(4, array_unique($nonces));
    }

    public function test_an_error_page_uses_its_own_nonce_for_its_inline_script(): void
    {
        $response = $this->get('/no-such-page')->assertNotFound();

        $this->assertStringContainsString('<script nonce="'.$this->nonceOf($response).'">', $response->getContent());
    }

    public function test_the_nonce_directive_prints_only_an_escaped_attribute(): void
    {
        $this->get('/login');

        $html = Blade::render('<script @nonce>1</script>');

        $this->assertMatchesRegularExpression('/^<script nonce="[A-Za-z0-9]{32}">1<\/script>$/', $html);
    }

    public function test_hsts_is_sent_only_on_a_secure_request_in_production(): void
    {
        config(['app.env' => 'production']);
        $secure = $this->get('https://tracker.test/login')->assertOk();
        $this->assertSame('max-age=31536000', $secure->headers->get('Strict-Transport-Security'));

        $this->assertNull($this->get('http://tracker.test/login')->headers->get('Strict-Transport-Security'), 'Plain http never gets HSTS.');

        config(['app.env' => 'local']);
        $this->assertNull($this->get('https://tracker.test/login')->headers->get('Strict-Transport-Security'), 'Non-production never gets HSTS.');
    }

    public function test_hsts_follows_its_config_keys_and_never_preloads(): void
    {
        config(['app.env' => 'production', 'security.hsts.max_age' => 600, 'security.hsts.include_subdomains' => true]);
        $this->assertSame('max-age=600; includeSubDomains', $this->get('https://tracker.test/login')->headers->get('Strict-Transport-Security'));

        config(['security.hsts.max_age' => 0]);
        $this->assertNull($this->get('https://tracker.test/login')->headers->get('Strict-Transport-Security'), 'A zero max-age turns HSTS off.');

        config(['security.hsts.max_age' => 31536000, 'security.hsts.enabled' => false]);
        $this->assertNull($this->get('https://tracker.test/login')->headers->get('Strict-Transport-Security'));

        config(['security.hsts.enabled' => true, 'security.hsts.include_subdomains' => false]);
        $this->assertStringNotContainsString('preload', (string) $this->get('https://tracker.test/login')->headers->get('Strict-Transport-Security'));
    }
}
