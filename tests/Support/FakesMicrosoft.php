<?php

namespace Tests\Support;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Configures the Microsoft client for a test and fakes its two HTTP
 * endpoints (token and JWKS). No request ever leaves the machine.
 */
trait FakesMicrosoft
{
    protected const TOKEN_URL = 'https://login.microsoftonline.com/organizations/oauth2/v2.0/token';

    protected const JWKS_URL = 'https://login.microsoftonline.com/organizations/discovery/v2.0/keys';

    protected function configureMicrosoft(): void
    {
        config([
            'microsoft.client_id' => FakeMicrosoftProvider::CLIENT_ID,
            'microsoft.client_secret' => FakeMicrosoftProvider::CLIENT_SECRET,
            'microsoft.redirect_uri' => 'https://tracker.example.test/auth/microsoft/callback',
        ]);
    }

    /**
     * Fakes the JWKS endpoint and, when given, the token endpoint.
     *
     * @param  array<string, mixed>|null  $tokenResponse
     */
    protected function fakeMicrosoft(FakeMicrosoftProvider $provider, ?array $tokenResponse = null, int $tokenStatus = 200): void
    {
        // Http::fake() appends stubs and the first match wins: start from a clean factory
        // so a second call in the same test really replaces the previous responses.
        Http::swap(new HttpFactory);

        $fakes = [self::JWKS_URL => Http::response($provider->jwks())];

        if ($tokenResponse !== null) {
            $fakes[self::TOKEN_URL] = Http::response($tokenResponse, $tokenStatus);
        }

        Http::fake($fakes);
    }

    protected function jwksRequestCount(): int
    {
        return Http::recorded(fn (Request $request) => $request->url() === self::JWKS_URL)->count();
    }

    /**
     * @return array<string, string>
     */
    protected function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }
}
