<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\FakeMicrosoftProvider as Provider;
use Tests\Support\FakesMicrosoft;
use Tests\TestCase;

class MicrosoftSignInTest extends TestCase
{
    use FakesMicrosoft;
    use FakesViteManifest;
    use RefreshDatabase;

    private const OID_EDWARD_SEGUREX = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const OID_EDWARD_DERIVADOS = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    private Company $segurex;

    private Company $derivados;

    private string $challenge = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        $this->configureMicrosoft();
        Log::spy();

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => Provider::TENANT_SEGUREX]);
        $this->derivados = Company::factory()->create(['slug' => 'derivados', 'tenant_id' => Provider::TENANT_DERIVADOS]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    /**
     * Visits the redirect route like a browser and returns state and nonce.
     *
     * @return array{0: string, 1: string}
     */
    private function begin(): array
    {
        $response = $this->get(route('auth.microsoft.redirect'));
        $response->assertRedirectContains('https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize');
        $query = $this->queryOf($response->headers->get('Location'));
        $this->challenge = $query['code_challenge'];

        return [$query['state'], $query['nonce']];
    }

    private function finishWith(string $state, string $idToken): TestResponse
    {
        $this->fakeMicrosoft(Provider::shared(), ['id_token' => $idToken, 'access_token' => 'fake-access-token']);

        return $this->get(route('auth.microsoft.callback', ['code' => 'fake-auth-code', 'state' => $state]));
    }

    /**
     * A complete sign-in round trip with the given claims.
     *
     * @param  array<string, mixed>  $claims
     */
    private function signInWith(array $claims = [], ?Provider $signer = null): TestResponse
    {
        [$state, $nonce] = $this->begin();

        return $this->finishWith($state, ($signer ?? Provider::shared())->idToken(['nonce' => $nonce, ...$claims]));
    }

    private function linkedUser(string $oid = self::OID_EDWARD_SEGUREX, ?Company $company = null, array $userState = []): User
    {
        $user = User::factory()->create(['email' => 'edward@segurex.test', ...$userState]);
        $this->link($user, $oid, $company ?? $this->segurex);

        return $user;
    }

    private function link(User $user, string $oid, Company $company): Identity
    {
        return Identity::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'tenant_id' => $company->tenant_id,
            'object_id' => $oid,
            'email' => 'old-address@example.test',
        ]);
    }

    private function assertRefusedToLogin(TestResponse $response): void
    {
        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('login');
        $this->assertGuest();
    }

    // --- the happy path ------------------------------------------------

    public function test_a_linked_identity_signs_its_user_in_and_lands_on_home(): void
    {
        $user = $this->linkedUser();

        [$state, $nonce] = $this->begin();
        $sessionBefore = session()->getId();
        $response = $this->finishWith($state, Provider::shared()->idToken(['nonce' => $nonce, 'email' => 'Edward.New@Segurex.test']));

        $response->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($sessionBefore, session()->getId(), 'The session id must be regenerated on sign-in.');
        $this->assertSame($this->segurex->id, $user->fresh()->company_id);
        $this->assertSame('edward.new@segurex.test', $user->identities()->first()->email);
        $this->assertSame($user->identities()->first()->id, session('identity_id'), 'The identity used is kept in the session.');
    }

    public function test_pkce_verifier_and_client_secret_reach_the_token_endpoint(): void
    {
        $this->linkedUser();

        $this->signInWith(['oid' => self::OID_EDWARD_SEGUREX]);

        Http::assertSent(function (Request $request) {
            if ($request->url() !== self::TOKEN_URL) {
                return false;
            }

            $verifier = $request['code_verifier'];
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

            return $request['client_secret'] === Provider::CLIENT_SECRET
                && $request['code'] === 'fake-auth-code'
                && $challenge === $this->challenge;
        });
    }

    public function test_sign_in_does_not_touch_the_role_and_ignores_role_claims(): void
    {
        $user = $this->linkedUser(userState: []);
        $this->assertSame('reader', $user->fresh()->role->value);

        $this->signInWith(['roles' => ['Admin', 'Gerencia'], 'role' => 'admin', 'groups' => ['admin']]);

        $this->assertAuthenticatedAs($user);
        $this->assertSame('reader', $user->fresh()->role->value);
    }

    public function test_one_person_with_two_identities_gets_the_brand_of_the_tenant_used(): void
    {
        $user = $this->linkedUser(self::OID_EDWARD_SEGUREX, $this->segurex);
        $this->link($user, self::OID_EDWARD_DERIVADOS, $this->derivados);

        $this->signInWith(['tid' => Provider::TENANT_SEGUREX, 'oid' => self::OID_EDWARD_SEGUREX]);
        $this->assertAuthenticatedAs($user);
        $this->get('/')->assertOk()->assertSee('data-brand="segurex"', false);
        $this->assertSame($this->segurex->id, $user->fresh()->company_id);

        auth()->logout();
        $this->flushSession();

        $this->signInWith(['tid' => Provider::TENANT_DERIVADOS, 'oid' => self::OID_EDWARD_DERIVADOS]);
        $this->assertAuthenticatedAs($user);
        $this->get('/')->assertOk()->assertSee('data-brand="derivados"', false);
        $this->assertSame($this->derivados->id, $user->fresh()->company_id);
        $this->assertSame(1, User::count(), 'Both identities belong to the same users row.');
    }

    public function test_the_same_object_id_in_another_tenant_is_a_different_identity(): void
    {
        $this->linkedUser(self::OID_EDWARD_SEGUREX, $this->segurex);

        $response = $this->signInWith(['tid' => Provider::TENANT_DERIVADOS, 'oid' => self::OID_EDWARD_SEGUREX]);

        $response->assertForbidden();
        $this->assertGuest();
        $this->assertDatabaseHas('identity_requests', ['tenant_id' => Provider::TENANT_DERIVADOS, 'object_id' => self::OID_EDWARD_SEGUREX]);
    }

    // --- unknown identities are never linked ---------------------------

    public function test_an_unknown_identity_creates_a_pending_request_and_logs_nobody_in(): void
    {
        $response = $this->signInWith(['oid' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'name' => 'Nueva Persona', 'email' => 'Nueva@Segurex.test']);

        $response->assertForbidden()->assertSee('pendiente', false);
        $this->assertGuest();
        $this->assertSame(0, User::count());
        $this->assertSame(0, Identity::count());

        $request = IdentityRequest::sole();
        $this->assertSame(Provider::TENANT_SEGUREX, $request->tenant_id);
        $this->assertSame('cccccccc-cccc-4ccc-8ccc-cccccccccccc', $request->object_id);
        $this->assertSame('nueva@segurex.test', $request->email);
        $this->assertSame('Nueva Persona', $request->name);
        $this->assertSame($this->segurex->id, $request->company_id);
        $this->assertNotNull($request->last_seen_at);
    }

    public function test_repeating_an_unknown_sign_in_updates_the_same_request(): void
    {
        $claims = ['oid' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'email' => 'first@segurex.test', 'name' => 'First Name'];
        $this->signInWith($claims);
        $firstSeen = IdentityRequest::sole()->last_seen_at;

        auth()->logout();
        $this->flushSession();
        $this->travel(5)->minutes();
        $this->signInWith([...$claims, 'email' => 'second@segurex.test', 'name' => 'Second Name'])->assertForbidden();

        $request = IdentityRequest::sole();
        $this->assertSame('second@segurex.test', $request->email);
        $this->assertSame('Second Name', $request->name);
        $this->assertTrue($request->last_seen_at->greaterThan($firstSeen));
    }

    public function test_a_user_with_the_same_email_but_another_object_id_is_neither_signed_in_nor_linked(): void
    {
        $user = $this->linkedUser(self::OID_EDWARD_SEGUREX);

        $response = $this->signInWith([
            'oid' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee',
            'email' => 'edward@segurex.test',
            'preferred_username' => 'edward@segurex.test',
        ]);

        $response->assertForbidden();
        $this->assertGuest();
        $this->assertSame(1, $user->identities()->count(), 'No identity may be linked by e-mail.');
        $this->assertSame(1, User::count());
        $this->assertSame('reader', $user->fresh()->role->value);
        $this->assertDatabaseHas('identity_requests', ['object_id' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', 'email' => 'edward@segurex.test']);
    }

    public function test_a_user_with_the_same_email_and_no_identity_at_all_is_not_signed_in(): void
    {
        $user = User::factory()->create(['email' => 'edward@segurex.test']);

        $this->signInWith(['email' => 'edward@segurex.test'])->assertForbidden();

        $this->assertGuest();
        $this->assertSame(0, $user->identities()->count());
        $this->assertNull($user->fresh()->company_id);
    }

    // --- the tenant allow-list -----------------------------------------

    public function test_a_tenant_that_is_not_allow_listed_gets_a_403_and_leaves_no_trace(): void
    {
        $stranger = '99999999-9999-4999-8999-999999999999';

        $response = $this->signInWith(['tid' => $stranger]);

        $response->assertForbidden();
        $this->assertGuest();
        $this->assertSame(0, IdentityRequest::count());
        $this->assertSame(0, User::count());
    }

    public function test_a_known_identity_is_refused_once_its_tenant_leaves_the_allow_list(): void
    {
        $this->linkedUser();
        $this->segurex->forceFill(['tenant_id' => null])->save();

        $this->signInWith()->assertForbidden();

        $this->assertGuest();
    }

    public function test_a_company_without_tenant_never_matches(): void
    {
        $this->segurex->forceFill(['tenant_id' => null])->save();
        $this->derivados->forceFill(['tenant_id' => null])->save();

        $this->signInWith()->assertForbidden();

        $this->assertSame(0, IdentityRequest::count());
    }

    // --- every verification failure refuses the sign-in -----------------

    public function test_a_wrong_state_is_refused_before_any_token_exchange(): void
    {
        $this->linkedUser();
        [, $nonce] = $this->begin();

        $response = $this->finishWith('forged-state-value', Provider::shared()->idToken(['nonce' => $nonce]));

        $this->assertRefusedToLogin($response);
        Http::assertNotSent(fn (Request $request) => $request->url() === self::TOKEN_URL);
    }

    public function test_a_wrong_nonce_is_refused(): void
    {
        $this->linkedUser();

        $this->assertRefusedToLogin($this->signInWith(['nonce' => 'nonce-from-another-session']));
    }

    public function test_a_bad_signature_is_refused(): void
    {
        $this->linkedUser();

        $this->assertRefusedToLogin($this->signInWith(signer: Provider::generate(Provider::shared()->kid)));
    }

    public function test_an_unknown_kid_triggers_exactly_one_jwks_refetch_and_then_signs_in(): void
    {
        $user = $this->linkedUser();
        $rotated = Provider::generate('rotated-key');
        Cache::put('microsoft.jwks', Provider::shared()->jwks(), 3600);

        [$state, $nonce] = $this->begin();
        Http::fake([
            self::JWKS_URL => Http::response(Provider::shared()->jwks($rotated)),
            self::TOKEN_URL => Http::response(['id_token' => $rotated->idToken(['nonce' => $nonce])]),
        ]);
        $response = $this->get(route('auth.microsoft.callback', ['code' => 'c', 'state' => $state]));

        $response->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, $this->jwksRequestCount());
    }

    public function test_an_issuer_that_does_not_match_the_tid_is_refused(): void
    {
        $this->linkedUser();

        $this->assertRefusedToLogin($this->signInWith([
            'iss' => 'https://login.microsoftonline.com/'.Provider::TENANT_DERIVADOS.'/v2.0',
        ]));
    }

    public function test_a_wrong_audience_is_refused(): void
    {
        $this->linkedUser();

        $this->assertRefusedToLogin($this->signInWith(['aud' => '12345678-1234-4234-8234-123456789012']));
    }

    public function test_an_expired_token_is_refused(): void
    {
        $this->linkedUser();

        $this->assertRefusedToLogin($this->signInWith(['exp' => time() - 3600]));
    }

    public function test_a_failed_token_exchange_is_refused(): void
    {
        $this->linkedUser();
        [$state] = $this->begin();
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant', 'error_description' => 'AADSTS70008'], 400)]);

        $response = $this->get(route('auth.microsoft.callback', ['code' => 'stale', 'state' => $state]));

        $this->assertRefusedToLogin($response);
        $response->assertSessionHasErrors(['login' => 'No pudimos iniciar tu sesión. Inténtalo de nuevo o contacta a TI.']);
    }

    public function test_an_error_from_microsoft_is_refused_without_exchanging_anything(): void
    {
        $this->linkedUser();
        [$state] = $this->begin();
        Http::fake();

        $response = $this->get(route('auth.microsoft.callback', [
            'error' => 'access_denied',
            'error_description' => 'AADSTS65004: The user declined to consent. <script>alert(1)</script>',
            'state' => $state,
        ]));

        $this->assertRefusedToLogin($response);
        $response->assertSessionHasErrors(['login' => 'No pudimos iniciar tu sesión. Inténtalo de nuevo o contacta a TI.']);
        Http::assertNothingSent();
    }

    public function test_a_callback_without_a_pending_authorization_request_is_refused(): void
    {
        $this->linkedUser();
        $this->fakeMicrosoft(Provider::shared(), ['id_token' => Provider::shared()->idToken()]);

        $response = $this->get(route('auth.microsoft.callback', ['code' => 'c', 'state' => 'anything']));

        $this->assertRefusedToLogin($response);
    }

    public function test_a_callback_without_code_or_state_is_refused(): void
    {
        $this->begin();

        $this->assertRefusedToLogin($this->get(route('auth.microsoft.callback')));
    }

    public function test_the_authorization_request_is_single_use(): void
    {
        $this->linkedUser();
        [$state, $nonce] = $this->begin();
        $token = Provider::shared()->idToken(['nonce' => $nonce]);

        $this->finishWith($state, $token)->assertRedirect('/');
        auth()->logout();

        $this->assertRefusedToLogin($this->finishWith($state, $token));
    }

    public function test_an_authorization_request_expires(): void
    {
        $this->linkedUser();
        [$state, $nonce] = $this->begin();
        $this->travel(11)->minutes();

        $response = $this->finishWith($state, Provider::shared()->idToken(['nonce' => $nonce]));

        $this->assertRefusedToLogin($response);
    }

    public function test_starting_without_an_app_registration_returns_to_the_login_page(): void
    {
        config(['microsoft.client_id' => null]);

        $this->assertRefusedToLogin($this->get(route('auth.microsoft.redirect')));
    }

    public function test_in_production_a_blank_redirect_uri_fails_closed_before_leaving_for_microsoft(): void
    {
        $this->app['env'] = 'production';
        config(['microsoft.redirect_uri' => null]);

        $response = $this->get(route('auth.microsoft.redirect'));

        $this->assertRefusedToLogin($response);
        $this->assertNull(session('microsoft.auth'));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => ($context['reason'] ?? null) === 'redirect_uri_not_configured')
            ->once();
    }

    public function test_in_production_a_configured_redirect_uri_still_starts_the_sign_in(): void
    {
        $this->app['env'] = 'production';

        $this->get(route('auth.microsoft.redirect'))
            ->assertRedirectContains('https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize')
            ->assertRedirectContains(rawurlencode('https://tracker.example.test/auth/microsoft/callback'));
    }

    public function test_outside_production_a_blank_redirect_uri_falls_back_to_the_app_url(): void
    {
        config(['microsoft.redirect_uri' => null]);

        $this->get(route('auth.microsoft.redirect'))
            ->assertRedirectContains(rawurlencode(url('/auth/microsoft/callback')));
    }

    // --- redirects, throttling and logging -----------------------------

    public function test_an_external_intended_url_is_never_followed(): void
    {
        $this->linkedUser();
        [$state, $nonce] = $this->begin();
        session(['url.intended' => 'https://evil.example.test/phish']);

        $this->finishWith($state, Provider::shared()->idToken(['nonce' => $nonce]))->assertRedirect('/');
    }

    public function test_a_scheme_relative_intended_url_is_never_followed(): void
    {
        $this->linkedUser();
        [$state, $nonce] = $this->begin();
        session(['url.intended' => '//evil.example.test/phish']);

        $this->finishWith($state, Provider::shared()->idToken(['nonce' => $nonce]))->assertRedirect('/');
    }

    public function test_a_same_site_intended_url_is_followed_as_a_relative_path(): void
    {
        $this->linkedUser();
        [$state, $nonce] = $this->begin();
        session(['url.intended' => url('/apps?estado=produccion')]);

        $this->finishWith($state, Provider::shared()->idToken(['nonce' => $nonce]))->assertRedirect('/apps?estado=produccion');
    }

    public function test_the_callback_is_throttled(): void
    {
        $this->fakeMicrosoft(Provider::shared());

        foreach (range(1, 20) as $attempt) {
            $this->assertNotSame(429, $this->get(route('auth.microsoft.callback', ['error' => 'x']))->status());
        }

        $this->get(route('auth.microsoft.callback', ['error' => 'x']))->assertStatus(429);
    }

    public function test_refusals_are_logged_without_tokens_codes_or_secrets(): void
    {
        $this->linkedUser();
        [$state, $nonce] = $this->begin();
        $token = Provider::shared()->idToken(['nonce' => $nonce, 'aud' => '12345678-1234-4234-8234-123456789012']);

        $this->finishWith($state, $token);

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []) use ($token, $state) {
            $dump = json_encode($context);

            return $message === 'Microsoft sign-in refused'
                && ($context['reason'] ?? null) === 'wrong_audience'
                && ! Str::contains($dump, [$token, 'fake-auth-code', Provider::CLIENT_SECRET, $state]);
        })->once();
    }
}
