<?php

namespace Tests\Support;

use Firebase\JWT\JWT;

/**
 * A simulated Microsoft identity platform for tests: an RSA key pair, the
 * matching JWKS document and a signer for id_tokens. No network is involved.
 */
final class FakeMicrosoftProvider
{
    public const CLIENT_ID = '00000000-0000-4000-8000-00000000c11e';

    public const CLIENT_SECRET = 'fake-client-secret-not-real';

    public const TENANT_SEGUREX = '11111111-1111-4111-8111-111111111111';

    public const TENANT_DERIVADOS = '22222222-2222-4222-8222-222222222222';

    private static ?self $shared = null;

    /**
     * @param  array<string, string>  $jwk
     */
    private function __construct(
        public readonly string $kid,
        private readonly string $privateKeyPem,
        private readonly array $jwk,
    ) {}

    /** One key pair per test run: RSA generation is slow. */
    public static function shared(): self
    {
        return self::$shared ??= self::generate('test-key-1');
    }

    public static function generate(string $kid): self
    {
        // Windows PHP builds ship an openssl.cnf next to the binary and
        // cannot generate keys without it.
        $config = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];

        if (file_exists($config)) {
            $options['config'] = $config;
        }

        $key = openssl_pkey_new($options);

        if ($key === false) {
            throw new \RuntimeException('Cannot generate an RSA key: '.openssl_error_string());
        }

        openssl_pkey_export($key, $pem, null, $options);

        $rsa = openssl_pkey_get_details($key)['rsa'];
        $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return new self($kid, $pem, [
            'kty' => 'RSA',
            'use' => 'sig',
            'kid' => $kid,
            'n' => $b64($rsa['n']),
            'e' => $b64($rsa['e']),
        ]);
    }

    /**
     * The JWKS document, optionally with the keys of other providers too.
     *
     * @return array{keys: list<array<string, string>>}
     */
    public function jwks(self ...$others): array
    {
        return ['keys' => array_map(fn (self $p) => $p->jwk, [$this, ...$others])];
    }

    /**
     * Claims of a valid Segurex id_token. Pass null to drop a claim.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function claims(array $overrides = []): array
    {
        $tenant = $overrides['tid'] ?? self::TENANT_SEGUREX;

        return array_filter([
            'iss' => 'https://login.microsoftonline.com/'.$tenant.'/v2.0',
            'aud' => self::CLIENT_ID,
            'tid' => $tenant,
            'oid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'name' => 'Edward Prueba',
            'email' => 'Edward.Prueba@segurex.test',
            'preferred_username' => 'edward.prueba@segurex.test',
            'nonce' => 'nonce-not-set',
            'iat' => time() - 10,
            'nbf' => time() - 10,
            'exp' => time() + 3600,
            ...$overrides,
        ], fn ($value) => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $overrides  claim overrides, see claims()
     * @param  array<string, mixed>  $header  extra JOSE header fields
     */
    public function idToken(array $overrides = [], array $header = [], ?string $kid = null): string
    {
        return JWT::encode(self::claims($overrides), $this->privateKeyPem, 'RS256', $kid ?? $this->kid, $header ?: null);
    }
}
