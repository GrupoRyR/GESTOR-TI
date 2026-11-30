<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

class LogoutTest extends TestCase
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

    /** Laravel skips CSRF checks in unit tests; switch them back on for one test. */
    private function enforceCsrf(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public function test_logout_signs_the_user_out_and_returns_to_login(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $response->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_logout_purges_the_browser_with_clear_site_data(): void
    {
        $response = $this->actingAs(User::factory()->create())->post('/logout');

        $response->assertHeader('Clear-Site-Data', '"cache", "storage"');
    }

    public function test_logout_invalidates_the_session_and_regenerates_the_token(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['microsoft.leftover' => 'x']);
        $idBefore = session()->getId();
        $tokenBefore = session()->token();

        $this->post('/logout');

        $this->assertNotSame($idBefore, session()->getId());
        $this->assertNotSame($tokenBefore, session()->token());
        $this->assertNull(session('microsoft.leftover'));
    }

    public function test_logout_only_answers_to_post(): void
    {
        $this->actingAs(User::factory()->create())->get('/logout')->assertStatus(405);
        $this->assertAuthenticated();
    }

    public function test_logout_without_a_csrf_token_is_rejected_and_keeps_the_session(): void
    {
        $this->enforceCsrf();

        $this->actingAs(User::factory()->create())->post('/logout')->assertStatus(419);

        $this->assertAuthenticated();
    }

    public function test_logout_with_a_valid_csrf_token_works(): void
    {
        $this->enforceCsrf();

        $this->actingAs(User::factory()->create())
            ->withSession(['_token' => 'known-token'])
            ->post('/logout', ['_token' => 'known-token'])
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_logout_for_a_guest_goes_to_login_without_clearing_anything(): void
    {
        $this->post('/logout')->assertRedirect(route('login'))->assertHeaderMissing('Clear-Site-Data');
    }

    public function test_signed_in_pages_show_the_user_menu_with_a_logout_form(): void
    {
        $user = User::factory()->create(['name' => 'Edward Prueba', 'email' => 'edward@segurex.test']);

        $this->signIn($user);
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<form method="POST" action="'.route('logout').'"', $html);
        $this->assertMatchesRegularExpression('/<form[^>]*data-logout[^>]*>\s*<input type="hidden" name="_token"/', $html);
        $this->assertStringContainsString('Cerrar sesión', $html);
        $this->assertStringContainsString('Cuenta de Edward Prueba', $html);
        $this->assertStringContainsString('>EP<', $html);
        $this->assertStringContainsString('edward@segurex.test', $html);
        $this->assertStringContainsString('data-theme-toggle', $html, 'The sun/moon theme button must stay.');
    }

    public function test_user_menu_uses_one_initial_for_a_single_name_and_escapes_the_name(): void
    {
        $user = User::factory()->create(['name' => '<b>Ana</b>']);

        $this->signIn($user);
        $html = $this->get('/')->getContent();

        $this->assertStringNotContainsString('<b>Ana</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;Ana&lt;/b&gt;', $html);
    }

    public function test_guest_pages_have_no_user_menu_or_logout_form(): void
    {
        $html = $this->get('/login')->getContent();

        $this->assertStringNotContainsString('data-logout', $html);
        $this->assertStringNotContainsString('Cerrar sesión', $html);
        $this->assertStringContainsString('data-theme-toggle', $html);
    }
}
