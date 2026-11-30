<?php

namespace Tests\Feature\Security;

use App\Support\Hardening\ContentSecurityPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\TestCase;

/**
 * Local development only: Vite's hot-reload server (`npm run dev`, a `public/hot` file) and the framework's debug
 * exception page need a few extra things the production policy never allows. Both relaxations are gated on APP_ENV not
 * being production, and the production policy must stay byte for byte what it was.
 */
class CspDevelopmentTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;

    private const DEV_SERVER = 'http://[::1]:5173';

    /** The policy of every production page, spelled out: this is what must never change by accident. */
    private const PRODUCTION_POLICY = "default-src 'self'; script-src 'self' 'nonce-%s'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
    }

    protected function tearDown(): void
    {
        @unlink($this->fakePublicPath.'/hot');
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function startHotServer(string $contents = self::DEV_SERVER): void
    {
        file_put_contents($this->fakePublicPath.'/hot', $contents."\n");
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
        $this->assertSame(1, preg_match("/'nonce-([A-Za-z0-9]{32})'/", $this->csp($response)['script-src'] ?? '', $match));

        return $match[1];
    }

    private function assertProductionPolicy(TestResponse $response, string $where): void
    {
        $this->assertSame(sprintf(self::PRODUCTION_POLICY, $this->nonceOf($response)), $response->headers->get('Content-Security-Policy'), $where);
    }

    // --- the pure policy ------------------------------------------------------------------------------

    public function test_without_a_development_server_the_policy_is_the_production_one(): void
    {
        $this->assertSame(sprintf(self::PRODUCTION_POLICY, 'abc'), ContentSecurityPolicy::header('abc'));
        $this->assertSame(ContentSecurityPolicy::header('abc'), ContentSecurityPolicy::header('abc', null));
    }

    public function test_a_development_server_extends_only_the_directives_vite_needs(): void
    {
        $directives = ContentSecurityPolicy::directives('abc', self::DEV_SERVER);

        $this->assertSame("'self' 'nonce-abc' http://[::1]:5173", $directives['script-src']);
        $this->assertSame("'self' http://[::1]:5173", $directives['style-src']);
        $this->assertSame("'self' http://[::1]:5173 ws://[::1]:5173", $directives['connect-src']);
        $this->assertSame("'self' http://[::1]:5173", $directives['font-src']);
        $this->assertSame("'self' data: http://[::1]:5173", $directives['img-src']);

        foreach (['default-src' => "'self'", 'object-src' => "'none'", 'base-uri' => "'self'", 'frame-ancestors' => "'none'", 'form-action' => "'self'"] as $name => $value) {
            $this->assertSame($value, $directives[$name], "{$name} is never relaxed.");
        }
        $this->assertStringNotContainsString('unsafe-', ContentSecurityPolicy::header('abc', self::DEV_SERVER));
    }

    public function test_an_https_development_server_uses_wss(): void
    {
        $this->assertSame("'self' https://dev.test:5173 wss://dev.test:5173", ContentSecurityPolicy::directives('abc', 'https://dev.test:5173')['connect-src']);
    }

    /** @return array<string, array{string, ?string}> */
    public static function hotFiles(): array
    {
        return [
            'laravel plugin default' => ["http://[::1]:5173\n", 'http://[::1]:5173'],
            'localhost' => ['http://localhost:5173', 'http://localhost:5173'],
            'no port' => ['http://localhost', 'http://localhost'],
            'https host' => ['https://app.test:5173', 'https://app.test:5173'],
            'a path is dropped' => ['http://127.0.0.1:5173/some/path?x=1', 'http://127.0.0.1:5173'],
            'credentials are dropped' => ['http://user:pass@localhost:5173', 'http://localhost:5173'],
            'empty' => ['', null],
            'blank' => ["  \n", null],
            'not a url' => ['not a url', null],
            'another scheme' => ['ftp://localhost:5173', null],
            'javascript' => ['javascript:alert(1)', null],
            'directive injection' => ['http://evil.test; script-src *', null],
            'quote injection' => ["http://evil.test' 'unsafe-inline", null],
            'space in host' => ['http://a b:5173', null],
            'wildcard host' => ['http://*:5173', null],
            'port out of range' => ['http://localhost:99999', null],
        ];
    }

    #[DataProvider('hotFiles')]
    public function test_the_origin_is_read_from_the_hot_file_or_rejected(string $contents, ?string $expected): void
    {
        $this->assertSame($expected, ContentSecurityPolicy::developmentOrigin($contents));
    }

    // --- the middleware: Vite ---------------------------------------------------------------------------

    public function test_vite_hot_mode_outside_production_allows_the_dev_server(): void
    {
        config(['app.env' => 'local']);
        $this->startHotServer();

        $csp = $this->csp($this->get('/login')->assertOk());

        $this->assertStringContainsString('http://[::1]:5173', $csp['script-src']);
        $this->assertStringContainsString('http://[::1]:5173', $csp['style-src']);
        $this->assertStringContainsString('ws://[::1]:5173', $csp['connect-src']);
    }

    public function test_the_page_loads_its_tags_from_the_origin_the_policy_allows(): void
    {
        config(['app.env' => 'local']);
        $this->startHotServer();

        $response = $this->get('/login')->assertOk();

        $this->assertStringContainsString(self::DEV_SERVER.'/@vite/client', $response->getContent());
        $this->assertStringContainsString("nonce=\"{$this->nonceOf($response)}\"", $response->getContent());
    }

    public function test_without_a_hot_file_a_local_environment_gets_the_production_policy(): void
    {
        config(['app.env' => 'local']);

        $this->assertProductionPolicy($this->get('/login')->assertOk(), 'local, no hot file');
    }

    public function test_a_hot_file_with_hostile_content_adds_nothing(): void
    {
        config(['app.env' => 'local']);
        $this->startHotServer('http://evil.test; script-src *');

        $this->assertProductionPolicy($this->get('/login')->assertOk(), 'hostile hot file');
    }

    public function test_production_is_never_relaxed_even_with_a_hot_file_and_debug_on(): void
    {
        config(['app.env' => 'production', 'app.debug' => true]);
        $this->startHotServer();
        Route::middleware('web')->get('/_boom', fn () => throw new RuntimeException('boom'));

        foreach (['/login', '/no-such-page', '/_boom'] as $path) {
            $this->assertProductionPolicy($this->get($path), "{$path} in production");
        }
    }

    // --- the middleware: the debug exception page ------------------------------------------------------

    public function test_the_debug_exception_page_gets_no_csp_outside_production_but_keeps_the_other_headers(): void
    {
        config(['app.env' => 'local', 'app.debug' => true]);
        Route::middleware('web')->get('/_boom', fn () => throw new RuntimeException('boom'));

        $response = $this->get('/_boom')->assertStatus(500);

        $this->assertNull($response->headers->get('Content-Security-Policy'), 'The framework exception page has inline style and script.');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_an_http_exception_page_is_ours_and_keeps_the_csp_even_in_local_debug(): void
    {
        config(['app.env' => 'local', 'app.debug' => true]);

        $this->assertProductionPolicy($this->get('/no-such-page')->assertNotFound(), '404 in local debug');
    }

    public function test_a_normal_page_keeps_the_csp_in_local_debug(): void
    {
        config(['app.env' => 'local', 'app.debug' => true]);

        $this->assertProductionPolicy($this->get('/login')->assertOk(), '/login in local debug');
    }

    public function test_with_debug_off_a_local_exception_page_keeps_the_csp(): void
    {
        config(['app.env' => 'local', 'app.debug' => false]);
        Route::middleware('web')->get('/_boom', fn () => throw new RuntimeException('boom'));

        $this->assertProductionPolicy($this->get('/_boom')->assertStatus(500), '500 with debug off');
    }
}
