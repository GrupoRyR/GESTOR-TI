<?php

namespace Tests\Feature\GestionIa;

use App\Models\Company;
use App\Models\IdentityRequest;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\GestionIa\PanelViewer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\FakeMicrosoftProvider as Provider;
use Tests\Support\FakesMicrosoft;
use Tests\TestCase;

/**
 * G2: signing in to the panel. A person listed in a project role but without a Tracker account gets a member-only
 * session (no Auth::login), only when the sign-in started from the panel. Invented data only.
 */
class GestionIaPanelSignInTest extends TestCase
{
    use FakesMicrosoft;
    use FakesViteManifest;
    use RefreshDatabase;

    private const OID = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        $this->configureMicrosoft();
        Log::spy();

        Company::factory()->create(['slug' => 'segurex', 'tenant_id' => Provider::TENANT_SEGUREX]);
        $app = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $role = ProjectRole::factory()->for($app, 'app')->create(['key' => 'gerente-cartera', 'name' => 'Gerente de cartera']);
        ProjectRoleMember::factory()->for($role, 'role')->create(['name' => 'Laura Méndez', 'email' => 'laura@segurex.test']);
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    /** Starts at the panel's «Iniciar sesión» and comes back from Microsoft with these claims. */
    private function signInFromThePanel(array $claims, string $return = 'listo'): TestResponse
    {
        $start = $this->get(route('gestion-ia.panel.sign-in', ['app' => 'APP-61', 'volver' => $return]));
        $start->assertRedirect(route('auth.microsoft.redirect'));

        $redirect = $this->get(route('auth.microsoft.redirect'));
        $query = $this->queryOf($redirect->headers->get('Location'));
        $this->fakeMicrosoft(Provider::shared(), [
            'id_token' => Provider::shared()->idToken(['nonce' => $query['nonce'], ...$claims]),
            'access_token' => 'fake-access-token',
        ]);

        return $this->get(route('auth.microsoft.callback', ['code' => 'fake-auth-code', 'state' => $query['state']]));
    }

    public function test_a_listed_person_without_an_account_gets_a_member_only_session(): void
    {
        $response = $this->signInFromThePanel(['oid' => self::OID, 'name' => 'Laura Méndez', 'email' => 'Laura@Segurex.test']);

        $response->assertRedirect(route('gestion-ia.panel.done', 'APP-61'));
        $this->assertGuest();
        $this->assertSame(0, User::count());
        $this->assertSame('laura@segurex.test', session(PanelViewer::SESSION_KEY)['email']);

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertSee('Laura Méndez');
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_the_window_mode_comes_back_to_the_panel_itself(): void
    {
        $this->signInFromThePanel(['oid' => self::OID, 'email' => 'laura@segurex.test'], 'panel')
            ->assertRedirect(route('gestion-ia.panel.show', ['app' => 'APP-61', 'modo' => 'ventana']));
    }

    public function test_a_person_who_is_no_member_still_gets_the_pending_page(): void
    {
        $this->signInFromThePanel(['oid' => self::OID, 'email' => 'otra@segurex.test'])->assertForbidden()->assertSee('pendiente', false);

        $this->assertNull(session(PanelViewer::SESSION_KEY));
        $this->assertSame(1, IdentityRequest::count());
    }

    public function test_a_member_signing_in_from_the_tracker_login_gets_no_member_session(): void
    {
        $redirect = $this->get(route('auth.microsoft.redirect'));
        $query = $this->queryOf($redirect->headers->get('Location'));
        $this->fakeMicrosoft(Provider::shared(), [
            'id_token' => Provider::shared()->idToken(['nonce' => $query['nonce'], 'oid' => self::OID, 'email' => 'laura@segurex.test']),
            'access_token' => 'fake-access-token',
        ]);

        $this->get(route('auth.microsoft.callback', ['code' => 'fake-auth-code', 'state' => $query['state']]))->assertForbidden();
        $this->assertNull(session(PanelViewer::SESSION_KEY));
    }

    public function test_only_fixed_return_values_are_accepted(): void
    {
        $this->get(route('gestion-ia.panel.sign-in', ['app' => 'APP-61', 'volver' => 'https://evil.example.test']))
            ->assertRedirect(route('auth.microsoft.redirect'));

        $this->assertSame(route('gestion-ia.panel.done', 'APP-61'), session('url.intended'));
    }
}
