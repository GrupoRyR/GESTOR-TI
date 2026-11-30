<?php

namespace Tests\Feature;

use Tests\TestCase;

class HomePageTest extends TestCase
{
    private string $publicPath;

    /**
     * The tests must not depend on a local `npm run build`: point Vite at a
     * throwaway public path holding a minimal manifest.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->publicPath = sys_get_temp_dir().'/tracker-apps-public-'.uniqid();
        mkdir($this->publicPath.'/build', 0777, true);
        file_put_contents($this->publicPath.'/build/manifest.json', json_encode([
            'resources/css/app.css' => [
                'file' => 'assets/app-test.css',
                'src' => 'resources/css/app.css',
                'isEntry' => true,
            ],
            'resources/js/header.js' => [
                'file' => 'assets/header-test.js',
                'src' => 'resources/js/header.js',
                'isEntry' => true,
            ],
        ]));

        $this->app->usePublicPath($this->publicPath);
    }

    protected function tearDown(): void
    {
        @unlink($this->publicPath.'/build/manifest.json');
        @rmdir($this->publicPath.'/build');
        @rmdir($this->publicPath);

        parent::tearDown();
    }

    public function test_home_requires_sign_in(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_login_declares_spanish_and_neutral_brand_for_guests(): void
    {
        $this->get('/login')
            ->assertSee('<html lang="es" data-brand="neutral">', false);
    }

    public function test_login_has_csrf_meta_and_both_theme_color_metas(): void
    {
        $this->get('/login')
            ->assertSee('<meta name="csrf-token" content="', false)
            ->assertSee('<meta name="theme-color" content="#F5F5F2" media="(prefers-color-scheme: light)">', false)
            ->assertSee('<meta name="theme-color" content="#121315" media="(prefers-color-scheme: dark)">', false);
    }

    public function test_anti_flash_script_comes_before_any_stylesheet_or_vite_output(): void
    {
        $html = $this->get('/login')->getContent();

        $script = strpos($html, "localStorage.getItem('g-theme')");
        $this->assertNotFalse($script, 'The anti-flash script is missing.');

        $asset = $this->firstAssetPosition($html);
        $this->assertNotFalse($asset, 'No stylesheet or Vite script was emitted.');
        $this->assertLessThan($asset, $script);
    }

    public function test_login_has_main_landmark_and_the_vitrina_instead_of_the_canvas(): void
    {
        $this->get('/login')
            ->assertSee('<main', false)
            ->assertSee('vitrina-slides', false)
            ->assertSee('g-topbar', false)
            ->assertSee('g-foot', false)
            ->assertDontSee('g-canvas', false);
    }

    /**
     * Regression guard: a fresh install copies `.env.example` and serves a
     * guest-accessible page (`/login`) before running any migration. The drivers it declares must not need
     * database tables, or the home page answers HTTP 500 ("no such table:
     * sessions"). phpunit.xml forces the array driver, which hides this.
     * ENV_EXAMPLE_PATH lets the test point at another file.
     */
    public function test_login_renders_with_the_env_example_drivers_before_any_migration(): void
    {
        $path = getenv('ENV_EXAMPLE_PATH') ?: base_path('.env.example');
        $env = file_get_contents($path);
        $this->assertNotFalse($env, 'Cannot read '.$path);

        foreach (['SESSION_DRIVER' => 'session.driver', 'CACHE_STORE' => 'cache.default'] as $key => $config) {
            $this->assertSame(1, preg_match('/^'.$key.'=(\S+)/m', $env, $match), $key.' is missing from .env.example');
            config([$config => $match[1]]);
        }

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        $this->get('/login')->assertOk();
    }

    private function firstAssetPosition(string $html): int|false
    {
        $positions = array_filter([
            strpos($html, '<link rel="stylesheet"'),
            strpos($html, '<link rel="modulepreload"'),
            strpos($html, '<script type="module"'),
        ], fn ($p) => $p !== false);

        return $positions === [] ? false : min($positions);
    }
}
