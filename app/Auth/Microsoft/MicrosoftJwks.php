<?php

namespace App\Auth\Microsoft;

use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Microsoft's id_token signing keys: cached for a day, with one forced
 * refetch (at most once per cooldown) when a token names an unknown key id,
 * which is how Microsoft rolls its keys.
 */
final class MicrosoftJwks
{
    private const CACHE_KEY = 'microsoft.jwks';

    private const COOLDOWN_KEY = 'microsoft.jwks.refetch';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private readonly array $config) {}

    public function keyFor(string $kid): Key
    {
        $jwks = Cache::get(self::CACHE_KEY);
        $fresh = false;

        if (! is_array($jwks)) {
            $jwks = $this->fetch();
            $fresh = true;
        }

        $jwk = $this->find($jwks, $kid);

        if ($jwk === null && ! $fresh && Cache::add(self::COOLDOWN_KEY, 1, (int) $this->config['jwks_refetch_cooldown'])) {
            $jwk = $this->find($this->fetch(), $kid);
        }

        if ($jwk === null) {
            throw new MicrosoftSignInException('unknown_kid');
        }

        try {
            $key = JWK::parseKey($jwk, 'RS256');
        } catch (\Throwable $e) {
            throw new MicrosoftSignInException('invalid_jwk', $e);
        }

        return $key ?? throw new MicrosoftSignInException('invalid_jwk');
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(): array
    {
        try {
            $response = Http::timeout((int) $this->config['http_timeout'])
                ->acceptJson()
                ->get($this->config['jwks_uri']);
        } catch (ConnectionException $e) {
            throw new MicrosoftSignInException('jwks_unreachable', $e);
        }

        $jwks = $response->successful() ? $response->json() : null;

        if (! is_array($jwks) || ! is_array($jwks['keys'] ?? null)) {
            throw new MicrosoftSignInException('jwks_invalid');
        }

        Cache::put(self::CACHE_KEY, $jwks, (int) $this->config['jwks_ttl']);

        return $jwks;
    }

    /**
     * @param  array<string, mixed>  $jwks
     * @return array<string, mixed>|null
     */
    private function find(array $jwks, string $kid): ?array
    {
        foreach ($jwks['keys'] ?? [] as $jwk) {
            if (is_array($jwk) && ($jwk['kid'] ?? null) === $kid) {
                return $jwk;
            }
        }

        return null;
    }
}
