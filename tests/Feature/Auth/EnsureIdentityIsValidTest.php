<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\Identity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\FakeMicrosoftProvider as Provider;
use Tests\Support\FakesMicrosoft;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * A live session is only as good as the identity it was created with: every
 * authenticated request re-checks that identity against the allow-list.
 */
class EnsureIdentityIsValidTest extends TestCase
{
    use FakesMicrosoft;
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private Company $segurex;

    private Company $derivados;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => Provider::TENANT_SEGUREX]);
        $this->derivados = Company::factory()->create(['slug' => 'derivados', 'tenant_id' => Provider::TENANT_DERIVADOS]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function assertLoggedOutToLogin(): void
    {
        $this->get('/')->assertRedirect(route('login'))->assertSessionHasErrors('login');
        $this->assertGuest();
    }

    public function test_a_valid_identity_passes_on_every_request(): void
    {
        $this->signIn(User::factory()->create(), $this->segurex);

        $this->get('/')->assertOk();
        $this->get('/')->assertOk();
        $this->assertAuthenticated();
    }

    public function test_deleting_the_identity_while_signed_in_logs_the_user_out(): void
    {
        $identity = $this->signIn(User::factory()->create(), $this->segurex);
        $this->get('/')->assertOk();

        $identity->delete();

        $this->assertLoggedOutToLogin();
    }

    public function test_removing_the_tenant_from_the_allow_list_logs_the_user_out(): void
    {
        $this->signIn(User::factory()->create(), $this->segurex);
        $this->get('/')->assertOk();

        $this->segurex->forceFill(['tenant_id' => null])->save();

        $this->assertLoggedOutToLogin();
    }

    public function test_changing_the_companys_tenant_logs_the_user_out(): void
    {
        $this->signIn(User::factory()->create(), $this->segurex);

        $this->segurex->forceFill(['tenant_id' => '33333333-3333-4333-8333-333333333333'])->save();

        $this->assertLoggedOutToLogin();
    }

    public function test_an_identity_whose_tenant_belongs_to_another_company_is_refused(): void
    {
        $identity = $this->signIn(User::factory()->create(), $this->segurex);

        // The identity claims the Derivados tenant but still points at Segurex.
        $identity->forceFill(['tenant_id' => Provider::TENANT_DERIVADOS])->save();

        $this->assertLoggedOutToLogin();
    }

    public function test_an_identity_that_belongs_to_a_different_user_is_refused(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $identity = $this->signIn($user, $this->segurex);

        $identity->forceFill(['user_id' => $other->id])->save();

        $this->assertLoggedOutToLogin();
    }

    public function test_a_session_without_an_identity_id_is_refused(): void
    {
        // Sessions created before identity ids were stored.
        $this->actingAs(User::factory()->create());

        $this->assertLoggedOutToLogin();
    }

    public function test_a_session_pointing_at_a_missing_identity_is_refused(): void
    {
        $this->actingAs(User::factory()->create())->withSession(['identity_id' => 999999]);

        $this->assertLoggedOutToLogin();
    }

    public function test_the_session_is_invalidated_and_the_token_regenerated_on_refusal(): void
    {
        $this->signIn(User::factory()->create(), $this->segurex)->delete();
        $this->withSession(['leftover' => 'x']);
        $idBefore = session()->getId();
        $tokenBefore = session()->token();

        $this->get('/');

        $this->assertNotSame($idBefore, session()->getId());
        $this->assertNotSame($tokenBefore, session()->token());
        $this->assertNull(session('leftover'));
        $this->assertNull(session('identity_id'));
    }

    public function test_the_refusal_shows_a_neutral_spanish_message_on_the_login_page(): void
    {
        $this->signIn(User::factory()->create(), $this->segurex)->delete();

        $this->followingRedirects()->get('/')
            ->assertOk()
            ->assertSee('data-brand="neutral"', false)
            ->assertSee('Tu sesión ya no es válida. Inicia sesión de nuevo.');
    }

    public function test_one_person_with_two_identities_keeps_working_after_the_other_tenants_identity_is_deleted(): void
    {
        $user = User::factory()->create();
        $viaSegurex = $this->signIn($user, $this->segurex);
        Identity::factory()->create([
            'user_id' => $user->id,
            'company_id' => $this->derivados->id,
            'tenant_id' => Provider::TENANT_DERIVADOS,
        ])->delete();

        $this->get('/')->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->assertSame($viaSegurex->id, session('identity_id'));
    }

    public function test_logout_still_works_when_the_identity_is_no_longer_valid(): void
    {
        $this->signIn(User::factory()->create(), $this->segurex)->delete();

        $this->post('/logout')->assertRedirect(route('login'))->assertHeader('Clear-Site-Data');

        $this->assertGuest();
    }

    public function test_logout_works_for_a_session_without_an_identity_id(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/logout')->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_logout_works_after_the_tenant_left_the_allow_list(): void
    {
        $this->signIn(User::factory()->create(), $this->segurex);
        $this->segurex->forceFill(['tenant_id' => null])->save();

        $this->post('/logout')->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_the_login_page_is_reachable_after_a_refusal_without_a_redirect_loop(): void
    {
        $this->signIn(User::factory()->create(), $this->segurex)->delete();
        $this->get('/')->assertRedirect(route('login'));

        $this->get('/login')->assertOk();
    }
}
