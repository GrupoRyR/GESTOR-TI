<?php

namespace Tests\Feature\Tracker;

use App\Enums\UserRole;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

class TrackerAccessTest extends TrackerTestCase
{
    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_home_route_is_named_home_and_serves_the_tracker(): void
    {
        $this->assertSame('/', route('home', absolute: false));

        $this->signInAs();

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Implementación de Apps');
    }

    /**
     * @return array<string, array{UserRole}>
     */
    public static function everyRole(): array
    {
        return array_combine(
            array_map(fn (UserRole $r) => $r->value, UserRole::cases()),
            array_map(fn (UserRole $r) => [$r], UserRole::cases()),
        );
    }

    #[DataProvider('everyRole')]
    public function test_every_role_sees_the_list(UserRole $role): void
    {
        $this->signInAs($role);

        $this->get('/')->assertOk();
    }

    public function test_user_without_a_known_role_is_forbidden(): void
    {
        $user = User::factory()->create();
        $user->setRawAttributes(array_merge($user->getAttributes(), ['role' => 'nonsense']));
        $this->signIn($user);

        $this->get('/')->assertForbidden();
    }

    public function test_forbidden_page_is_spanish_branded_and_offers_logout(): void
    {
        $user = User::factory()->create();
        $user->setRawAttributes(array_merge($user->getAttributes(), ['role' => 'nonsense']));
        $this->signIn($user);

        $html = $this->get('/')->assertForbidden()->getContent();

        $this->assertStringContainsString('<html lang="es"', $html);
        $this->assertStringContainsString('Acceso denegado', $html);
        $this->assertStringNotContainsString('Forbidden', $html);
        $this->assertStringNotContainsString('This action is unauthorized', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        // The page body has its own logout form, besides the one in the account menu.
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'action="'.route('logout').'"'));
        // Ventana: errors share the sign-in's still neutral Vitrina (glass-segurex ventana.md «Sign-in and error pages»).
        $this->assertMatchesRegularExpression('/<body[^>]*class="[^"]*\bvitrina vitrina--quieta\b/', $html);
    }

    public function test_forbidden_page_renders_for_requests_without_a_user_or_a_session(): void
    {
        Route::middleware('web')->get('/__forbidden-web', fn () => abort(403));
        Route::get('/__forbidden-bare', fn () => abort(403));

        foreach (['/__forbidden-web', '/__forbidden-bare'] as $url) {
            $html = $this->get($url)->assertForbidden()->getContent();

            $this->assertStringContainsString('<html lang="es" data-brand="neutral">', $html, $url);
            $this->assertStringContainsString('Acceso denegado', $html, $url);
            $this->assertStringNotContainsString('action="'.route('logout').'"', $html, $url);
        }
    }

    public function test_page_declares_spanish_a_main_landmark_and_a_single_h1(): void
    {
        $this->signInAs();

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<html lang="es"', $html);
        $this->assertSame(1, substr_count($html, '<main'));
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    public function test_ids_are_unique_in_both_views(): void
    {
        $this->signInAs();
        TrackedApp::factory()->count(3)->create();

        foreach (['/', '/?view=board'] as $url) {
            preg_match_all('/\sid="([^"]+)"/', $this->get($url)->getContent(), $matches);

            $this->assertSame(array_values(array_unique($matches[1])), $matches[1], "Duplicate ids in $url");
        }
    }

    public function test_page_has_no_unescaped_output_primitives(): void
    {
        // Safe-output rule of the glass skill: stored data goes through {{ }} only.
        $files = array_merge(
            glob(resource_path('views/tracker/*.blade.php')),
            glob(resource_path('views/components/tracker/*.blade.php')),
        );
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $source = file_get_contents($file);
            $this->assertStringNotContainsString('{!!', $source, basename($file));
            $this->assertStringNotContainsString('innerHTML', $source, basename($file));
        }
    }
}
