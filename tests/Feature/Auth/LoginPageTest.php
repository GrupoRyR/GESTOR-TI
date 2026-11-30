<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\TestCase;

class LoginPageTest extends TestCase
{
    use FakesViteManifest;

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

    public function test_guests_are_redirected_from_home_to_login(): void
    {
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_login_page_is_neutral_and_spanish(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('<html lang="es" data-brand="neutral">', false)
            ->assertSee('Iniciar sesión con Microsoft');
    }

    public function test_login_uses_the_ink_button_and_never_company_colors(): void
    {
        $html = $this->get('/login')->getContent();

        $this->assertStringContainsString('g-btn--ink', $html);
        $this->assertStringNotContainsString('g-btn--primary', $html);
        $this->assertStringNotContainsString('--brand-', $html);
        $this->assertStringNotContainsString('bg-brand', $html);
        $this->assertStringNotContainsString('text-brand', $html);
    }

    public function test_login_button_points_to_the_microsoft_redirect_route(): void
    {
        $this->get('/login')->assertSee('href="'.route('auth.microsoft.redirect').'"', false);
    }

    public function test_login_page_has_the_glass_landmarks_and_unique_ids(): void
    {
        $response = $this->get('/login')->assertSee('<main', false)->assertSee('g-card', false)->assertSee('g-foot', false);

        preg_match_all('/\sid="([^"]+)"/', $response->getContent(), $matches);
        $this->assertSame(array_unique($matches[1]), $matches[1], 'Duplicate ids in the page.');
    }

    public function test_login_is_the_vitrina_not_the_plain_glass_canvas(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<body[^>]*class="[^"]*\bvitrina\b/', $html);
        $this->assertDoesNotMatchRegularExpression('/<body[^>]*class="[^"]*\bg-canvas\b/', $html);
        // Ventana: the still Vitrina (no carousel), so the card is glass from the first frame; the top bar keeps the sun/moon theme button.
        $this->assertMatchesRegularExpression('/<body[^>]*class="[^"]*\bvitrina--quieta\b/', $html);
        $this->assertStringContainsString('data-theme-toggle', $html);
    }

    public function test_vitrina_has_one_still_decorative_photo_and_a_veil(): void
    {
        $html = $this->get('/login')->getContent();

        // One still photo (an empty .vitrina-slides, no carousel slides) and the veil, both decorative.
        $this->assertStringContainsString('<div class="vitrina-slides" aria-hidden="true"></div>', $html);
        $this->assertStringNotContainsString('vitrina-slide"', $html);
        $this->assertMatchesRegularExpression('/<section[^>]*class="g-card g-vidrio\b/', $html);
        $this->assertStringContainsString('<div class="vitrina-veil" aria-hidden="true"></div>', $html);
    }

    public function test_login_shows_the_project_logo_as_an_accessible_image(): void
    {
        $html = $this->get('/login')->getContent();

        $this->assertMatchesRegularExpression('/<svg[^>]*data-app-logo[^>]*role="img"[^>]*aria-label="'.preg_quote(config('app.name'), '/').'"/u', $html);
        // Neutral page: the logo carries no company color.
        $this->assertDoesNotMatchRegularExpression('/data-app-logo.*?(#[0-9a-f]{3,6}|var\(--brand)/is', $html);
    }

    public function test_a_refused_sign_in_shows_a_generic_alert_on_the_login_page(): void
    {
        $this->followingRedirects()
            ->get(route('auth.microsoft.callback', ['error' => 'access_denied', 'error_description' => '<script>alert(1)</script>']))
            ->assertOk()
            ->assertSee('role="alert"', false)
            ->assertSee('No pudimos iniciar tu sesión. Inténtalo de nuevo o contacta a TI.')
            ->assertDontSee('alert(1)', false);
    }

    public function test_signed_in_users_are_sent_away_from_login(): void
    {
        $this->actingAs(User::factory()->make())->get('/login')->assertRedirect('/');
    }
}
