<?php

namespace Tests\Feature\Auth;

use App\Auth\Microsoft\MicrosoftClaims;
use App\Auth\Microsoft\MicrosoftOidcClient;
use App\Auth\Microsoft\MicrosoftSignInException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeMicrosoftProvider as Provider;
use Tests\Support\FakesMicrosoft;
use Tests\TestCase;

class MicrosoftOidcClientTest extends TestCase
{
    use FakesMicrosoft;

    private const NONCE = 'expected-nonce-value';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMicrosoft();
    }

    private function client(): MicrosoftOidcClient
    {
        return app(MicrosoftOidcClient::class);
    }

    private function assertRefused(string $reason, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected the sign-in to be refused with: '.$reason);
        } catch (MicrosoftSignInException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $header
     */
    private function verify(array $claims = [], array $header = [], ?string $kid = null): MicrosoftClaims
    {
        $this->fakeMicrosoft(Provider::shared());
        $token = Provider::shared()->idToken(['nonce' => self::NONCE, ...$claims], $header, $kid);

        return $this->client()->verifyIdToken($token, self::NONCE);
    }

    public function test_authorization_url_uses_pkce_s256_state_nonce_and_account_picker(): void
    {
        $request = $this->client()->beginAuthorization();
        $query = $this->queryOf($request->url);

        $this->assertStringStartsWith('https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize?', $request->url);
        $this->assertSame(Provider::CLIENT_ID, $query['client_id']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('openid profile email', $query['scope']);
        $this->assertSame('select_account', $query['prompt']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame($request->state, $query['state']);
        $this->assertSame($request->nonce, $query['nonce']);
        $this->assertSame('https://tracker.example.test/auth/microsoft/callback', $query['redirect_uri']);

        $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $request->codeVerifier, true)), '+/', '-_'), '=');
        $this->assertSame($expectedChallenge, $query['code_challenge']);
        $this->assertGreaterThanOrEqual(43, strlen($request->codeVerifier));
        $this->assertNotSame($request->state, $request->nonce);
    }

    public function test_every_authorization_request_gets_fresh_random_values(): void
    {
        $first = $this->client()->beginAuthorization();
        $second = $this->client()->beginAuthorization();

        $this->assertNotSame($first->state, $second->state);
        $this->assertNotSame($first->nonce, $second->nonce);
        $this->assertNotSame($first->codeVerifier, $second->codeVerifier);
    }

    public function test_redirect_uri_defaults_to_the_callback_of_the_app_url(): void
    {
        config(['microsoft.redirect_uri' => null]);

        $query = $this->queryOf($this->client()->beginAuthorization()->url);

        $this->assertSame(url('/auth/microsoft/callback'), $query['redirect_uri']);
    }

    public function test_in_production_a_blank_redirect_uri_is_refused_instead_of_using_the_host(): void
    {
        $this->app['env'] = 'production';
        config(['microsoft.redirect_uri' => null]);

        $this->assertRefused('redirect_uri_not_configured', fn () => $this->client()->beginAuthorization());
        $this->assertRefused('redirect_uri_not_configured', fn () => $this->client()->exchangeCode('code', 'verifier'));
    }

    public function test_it_refuses_to_start_when_the_app_registration_is_not_configured(): void
    {
        config(['microsoft.client_id' => null]);

        $this->assertRefused('not_configured', fn () => $this->client()->beginAuthorization());
    }

    public function test_code_exchange_sends_client_secret_and_code_verifier_as_a_form(): void
    {
        $this->fakeMicrosoft(Provider::shared(), ['id_token' => 'the.id.token']);

        $idToken = $this->client()->exchangeCode('auth-code-123', 'verifier-abc');

        $this->assertSame('the.id.token', $idToken);

        Http::assertSent(function (Request $request) {
            return $request->url() === self::TOKEN_URL
                && $request->method() === 'POST'
                && $request->isForm()
                && $request['grant_type'] === 'authorization_code'
                && $request['client_id'] === Provider::CLIENT_ID
                && $request['client_secret'] === Provider::CLIENT_SECRET
                && $request['code'] === 'auth-code-123'
                && $request['code_verifier'] === 'verifier-abc'
                && $request['redirect_uri'] === 'https://tracker.example.test/auth/microsoft/callback';
        });
    }

    public function test_token_endpoint_error_is_refused_without_leaking_the_body(): void
    {
        $this->fakeMicrosoft(Provider::shared(), ['error' => 'invalid_grant', 'error_description' => 'secret details'], 400);

        try {
            $this->client()->exchangeCode('bad-code', 'verifier');
            $this->fail('Expected a refusal.');
        } catch (MicrosoftSignInException $e) {
            $this->assertSame('token_exchange_failed:invalid_grant', $e->reason);
            $this->assertStringNotContainsString('secret details', $e->getMessage());
        }
    }

    public function test_token_response_without_an_id_token_is_refused(): void
    {
        $this->fakeMicrosoft(Provider::shared(), ['access_token' => 'x']);

        $this->assertRefused('token_response_without_id_token', fn () => $this->client()->exchangeCode('c', 'v'));
    }

    public function test_a_valid_id_token_yields_normalized_claims(): void
    {
        $claims = $this->verify();

        $this->assertSame(Provider::TENANT_SEGUREX, $claims->tenantId);
        $this->assertSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $claims->objectId);
        $this->assertSame('Edward Prueba', $claims->name);
        $this->assertSame('edward.prueba@segurex.test', $claims->email);
    }

    public function test_guids_are_lower_cased_and_email_falls_back_to_preferred_username(): void
    {
        $claims = $this->verify([
            'oid' => 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA',
            'email' => null,
            'preferred_username' => 'Edward.Prueba@Segurex.Test',
            'name' => null,
        ]);

        $this->assertSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $claims->objectId);
        $this->assertSame('edward.prueba@segurex.test', $claims->email);
        $this->assertSame('edward.prueba@segurex.test', $claims->name);
    }

    public function test_an_id_token_without_a_usable_email_is_refused(): void
    {
        $this->assertRefused('missing_email', fn () => $this->verify(['email' => null, 'preferred_username' => 'not-an-email']));
    }

    public function test_a_bad_signature_is_refused(): void
    {
        $attacker = Provider::generate(Provider::shared()->kid);
        $this->fakeMicrosoft(Provider::shared());
        $token = $attacker->idToken(['nonce' => self::NONCE]);

        $this->assertRefused('bad_signature', fn () => $this->client()->verifyIdToken($token, self::NONCE));
    }

    public function test_a_tampered_payload_is_refused(): void
    {
        $this->fakeMicrosoft(Provider::shared());
        [$header, , $signature] = explode('.', Provider::shared()->idToken(['nonce' => self::NONCE]));
        $forgedClaims = Provider::claims(['nonce' => self::NONCE, 'oid' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb']);
        $forged = rtrim(strtr(base64_encode(json_encode($forgedClaims)), '+/', '-_'), '=');

        $this->assertRefused('bad_signature', fn () => $this->client()->verifyIdToken("$header.$forged.$signature", self::NONCE));
    }

    public function test_an_unsigned_token_with_alg_none_is_refused(): void
    {
        $b64 = fn (array $data) => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
        $token = $b64(['alg' => 'none', 'kid' => Provider::shared()->kid]).'.'.$b64(Provider::claims(['nonce' => self::NONCE])).'.';
        $this->fakeMicrosoft(Provider::shared());

        $this->assertRefused('unsupported_algorithm', fn () => $this->client()->verifyIdToken($token, self::NONCE));
    }

    public function test_an_hmac_token_keyed_with_public_key_material_is_refused(): void
    {
        $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $head = $b64(json_encode(['alg' => 'HS256', 'kid' => Provider::shared()->kid, 'typ' => 'JWT']));
        $body = $b64(json_encode(Provider::claims(['nonce' => self::NONCE])));
        $modulus = Provider::shared()->jwks()['keys'][0]['n'];
        $token = "$head.$body.".$b64(hash_hmac('sha256', "$head.$body", $modulus, true));
        $this->fakeMicrosoft(Provider::shared());

        $this->assertRefused('unsupported_algorithm', fn () => $this->client()->verifyIdToken($token, self::NONCE));
    }

    public function test_a_malformed_token_is_refused(): void
    {
        $this->assertRefused('malformed_token', fn () => $this->client()->verifyIdToken('not-a-jwt', self::NONCE));
    }

    public function test_a_wrong_nonce_is_refused(): void
    {
        $this->assertRefused('wrong_nonce', fn () => $this->verify(['nonce' => 'someone-elses-nonce']));
    }

    public function test_a_missing_nonce_is_refused(): void
    {
        $this->assertRefused('wrong_nonce', fn () => $this->verify(['nonce' => null]));
    }

    public function test_an_empty_expected_nonce_never_matches(): void
    {
        $this->fakeMicrosoft(Provider::shared());
        $token = Provider::shared()->idToken(['nonce' => '']);

        $this->assertRefused('wrong_nonce', fn () => $this->client()->verifyIdToken($token, ''));
    }

    public function test_a_wrong_audience_is_refused(): void
    {
        $this->assertRefused('wrong_audience', fn () => $this->verify(['aud' => '99999999-9999-4999-8999-999999999999']));
    }

    public function test_an_issuer_that_does_not_match_the_tokens_own_tenant_is_refused(): void
    {
        $this->assertRefused('wrong_issuer', fn () => $this->verify([
            'tid' => Provider::TENANT_SEGUREX,
            'iss' => 'https://login.microsoftonline.com/'.Provider::TENANT_DERIVADOS.'/v2.0',
        ]));
    }

    public function test_a_v1_or_foreign_issuer_is_refused(): void
    {
        $this->assertRefused('wrong_issuer', fn () => $this->verify(['iss' => 'https://sts.windows.net/'.Provider::TENANT_SEGUREX.'/']));
        $this->assertRefused('wrong_issuer', fn () => $this->verify(['iss' => 'https://evil.example.test/'.Provider::TENANT_SEGUREX.'/v2.0']));
    }

    public function test_a_tid_that_is_not_a_guid_is_refused(): void
    {
        $this->assertRefused('invalid_tid', fn () => $this->verify(['tid' => 'contoso', 'iss' => 'https://login.microsoftonline.com/contoso/v2.0']));
    }

    public function test_a_missing_or_malformed_oid_is_refused(): void
    {
        $this->assertRefused('invalid_oid', fn () => $this->verify(['oid' => null]));
        $this->assertRefused('invalid_oid', fn () => $this->verify(['oid' => 'not-a-guid']));
    }

    public function test_an_expired_token_is_refused(): void
    {
        $this->assertRefused('token_expired', fn () => $this->verify(['exp' => time() - 3600]));
    }

    public function test_a_token_expired_within_the_leeway_is_still_accepted(): void
    {
        $this->assertSame(Provider::TENANT_SEGUREX, $this->verify(['exp' => time() - 20])->tenantId);
    }

    public function test_a_token_without_exp_is_refused(): void
    {
        $this->assertRefused('missing_exp', fn () => $this->verify(['exp' => null]));
    }

    public function test_a_token_valid_only_in_the_future_is_refused(): void
    {
        $this->assertRefused('token_not_yet_valid', fn () => $this->verify(['nbf' => time() + 3600, 'iat' => time() + 3600]));
    }

    public function test_signing_keys_are_fetched_once_and_cached(): void
    {
        $this->fakeMicrosoft(Provider::shared());
        $token = Provider::shared()->idToken(['nonce' => self::NONCE]);

        $this->client()->verifyIdToken($token, self::NONCE);
        $this->client()->verifyIdToken($token, self::NONCE);

        $this->assertSame(1, $this->jwksRequestCount());
        $this->assertTrue(Cache::has('microsoft.jwks'));
    }

    public function test_an_unknown_kid_triggers_exactly_one_forced_refetch(): void
    {
        $old = Provider::shared();
        $rotated = Provider::generate('rotated-key');
        Cache::put('microsoft.jwks', $old->jwks(), 3600);
        Http::fake([self::JWKS_URL => Http::response($old->jwks($rotated))]);
        $token = $rotated->idToken(['nonce' => self::NONCE]);

        $claims = $this->client()->verifyIdToken($token, self::NONCE);

        $this->assertSame(Provider::TENANT_SEGUREX, $claims->tenantId);
        $this->assertSame(1, $this->jwksRequestCount());
    }

    public function test_a_kid_that_never_appears_is_refused_after_a_single_refetch(): void
    {
        $unknown = Provider::generate('never-published');
        Cache::put('microsoft.jwks', Provider::shared()->jwks(), 3600);
        Http::fake([self::JWKS_URL => Http::response(Provider::shared()->jwks())]);
        $token = $unknown->idToken(['nonce' => self::NONCE]);

        $this->assertRefused('unknown_kid', fn () => $this->client()->verifyIdToken($token, self::NONCE));
        $this->assertRefused('unknown_kid', fn () => $this->client()->verifyIdToken($token, self::NONCE));

        // The cooldown stops an attacker from making us refetch on every request.
        $this->assertSame(1, $this->jwksRequestCount());
    }

    public function test_an_empty_cache_with_an_unknown_kid_fetches_only_once(): void
    {
        $unknown = Provider::generate('never-published');
        $this->fakeMicrosoft(Provider::shared());
        $token = $unknown->idToken(['nonce' => self::NONCE]);

        $this->assertRefused('unknown_kid', fn () => $this->client()->verifyIdToken($token, self::NONCE));

        $this->assertSame(1, $this->jwksRequestCount());
    }

    public function test_a_broken_jwks_endpoint_refuses_the_sign_in(): void
    {
        Http::fake([self::JWKS_URL => Http::response('<html>oops</html>', 502)]);
        $token = Provider::shared()->idToken(['nonce' => self::NONCE]);

        $this->assertRefused('jwks_invalid', fn () => $this->client()->verifyIdToken($token, self::NONCE));
    }
}
