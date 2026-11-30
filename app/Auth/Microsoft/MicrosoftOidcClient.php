<?php

namespace App\Auth\Microsoft;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Small OpenID Connect authorization-code client (PKCE S256) for the
 * multi-tenant "organizations" authority. It exists instead of a generic
 * OAuth package because every id_token claim that matters here (signature,
 * issuer, audience, nonce, tenant) must be checked explicitly.
 */
final class MicrosoftOidcClient
{
    private const GUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly MicrosoftJwks $jwks,
    ) {}

    public function beginAuthorization(): AuthorizationRequest
    {
        $this->assertConfigured();

        $state = Str::random(40);
        $nonce = Str::random(40);
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $query = http_build_query([
            'client_id' => $this->config['client_id'],
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri(),
            'response_mode' => 'query',
            'scope' => implode(' ', $this->config['scopes']),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);

        return new AuthorizationRequest(
            $this->config['authority'].'/oauth2/v2.0/authorize?'.$query,
            $state,
            $nonce,
            $verifier,
        );
    }

    /**
     * Exchanges the authorization code and returns the verified claims.
     */
    public function claimsFromCode(string $code, string $codeVerifier, string $expectedNonce): MicrosoftClaims
    {
        return $this->verifyIdToken($this->exchangeCode($code, $codeVerifier), $expectedNonce);
    }

    /**
     * @return string the raw id_token
     */
    public function exchangeCode(string $code, string $codeVerifier): string
    {
        $this->assertConfigured();

        try {
            $response = Http::asForm()
                ->timeout((int) $this->config['http_timeout'])
                ->acceptJson()
                ->post($this->config['authority'].'/oauth2/v2.0/token', [
                    'grant_type' => 'authorization_code',
                    'client_id' => $this->config['client_id'],
                    'client_secret' => $this->config['client_secret'],
                    'code' => $code,
                    'redirect_uri' => $this->redirectUri(),
                    'code_verifier' => $codeVerifier,
                ]);
        } catch (ConnectionException $e) {
            throw new MicrosoftSignInException('token_endpoint_unreachable', $e);
        }

        if (! $response->successful()) {
            // Only Microsoft's short error code is kept; never the body.
            $error = $response->json('error');
            $suffix = is_string($error) ? Str::limit(preg_replace('/[^a-z_]/', '', $error), 40, '') : (string) $response->status();

            throw new MicrosoftSignInException('token_exchange_failed:'.$suffix);
        }

        $idToken = $response->json('id_token');

        if (! is_string($idToken) || $idToken === '') {
            throw new MicrosoftSignInException('token_response_without_id_token');
        }

        return $idToken;
    }

    public function verifyIdToken(string $idToken, string $expectedNonce): MicrosoftClaims
    {
        $this->assertConfigured();

        $segments = explode('.', $idToken);

        if (count($segments) !== 3) {
            throw new MicrosoftSignInException('malformed_token');
        }

        $header = json_decode(JWT::urlsafeB64Decode($segments[0]), true);

        if (! is_array($header) || ($header['alg'] ?? null) !== 'RS256') {
            throw new MicrosoftSignInException('unsupported_algorithm');
        }

        $kid = $header['kid'] ?? null;

        if (! is_string($kid) || $kid === '') {
            throw new MicrosoftSignInException('missing_kid');
        }

        $key = $this->jwks->keyFor($kid);

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = (int) $this->config['leeway'];

        try {
            $payload = (array) JWT::decode($idToken, $key);
        } catch (ExpiredException $e) {
            throw new MicrosoftSignInException('token_expired', $e);
        } catch (BeforeValidException $e) {
            throw new MicrosoftSignInException('token_not_yet_valid', $e);
        } catch (SignatureInvalidException $e) {
            throw new MicrosoftSignInException('bad_signature', $e);
        } catch (\Throwable $e) {
            throw new MicrosoftSignInException('invalid_token', $e);
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        return $this->claimsFrom($payload, $expectedNonce);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function claimsFrom(array $payload, string $expectedNonce): MicrosoftClaims
    {
        // php-jwt treats exp as optional; an id_token without it is refused.
        if (! isset($payload['exp'])) {
            throw new MicrosoftSignInException('missing_exp');
        }

        if (($payload['aud'] ?? null) !== $this->config['client_id']) {
            throw new MicrosoftSignInException('wrong_audience');
        }

        $nonce = $payload['nonce'] ?? null;

        if ($expectedNonce === '' || ! is_string($nonce) || ! hash_equals($expectedNonce, $nonce)) {
            throw new MicrosoftSignInException('wrong_nonce');
        }

        $tenantId = $payload['tid'] ?? null;

        if (! is_string($tenantId) || ! preg_match(self::GUID, $tenantId)) {
            throw new MicrosoftSignInException('invalid_tid');
        }

        // The issuer must be the one of the token's own tenant.
        if (($payload['iss'] ?? null) !== sprintf($this->config['issuer_template'], $tenantId)) {
            throw new MicrosoftSignInException('wrong_issuer');
        }

        $objectId = $payload['oid'] ?? null;

        if (! is_string($objectId) || ! preg_match(self::GUID, $objectId)) {
            throw new MicrosoftSignInException('invalid_oid');
        }

        $email = null;

        foreach (['email', 'preferred_username'] as $claim) {
            $candidate = $payload[$claim] ?? null;

            if (is_string($candidate) && filter_var(trim($candidate), FILTER_VALIDATE_EMAIL)) {
                $email = Str::lower(trim($candidate));
                break;
            }
        }

        if ($email === null) {
            throw new MicrosoftSignInException('missing_email');
        }

        $name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';

        return new MicrosoftClaims(
            Str::lower($tenantId),
            Str::lower($objectId),
            $name !== '' ? Str::limit($name, 255, '') : $email,
            $email,
        );
    }

    private function redirectUri(): string
    {
        if (filled($this->config['redirect_uri'] ?? null)) {
            return $this->config['redirect_uri'];
        }

        // The fallback is built from the request Host header, which a client
        // can influence behind a lax proxy: production must configure it.
        if (app()->isProduction()) {
            throw new MicrosoftSignInException('redirect_uri_not_configured');
        }

        return url('/auth/microsoft/callback');
    }

    private function assertConfigured(): void
    {
        if (blank($this->config['client_id'] ?? null) || blank($this->config['client_secret'] ?? null)) {
            throw new MicrosoftSignInException('not_configured');
        }
    }
}
