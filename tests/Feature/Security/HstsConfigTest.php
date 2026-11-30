<?php

namespace Tests\Feature\Security;

use App\Support\Hardening\HstsSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * SECURITY_HSTS_*: a typo must fall back to the secure default, never silently turn HSTS off or make the age 0.
 */
class HstsConfigTest extends TestCase
{
    /** Evaluates config/security.php with the given environment values, as `config:cache` would. */
    private function securityConfig(array $env): array
    {
        $keys = ['SECURITY_HSTS_ENABLED', 'SECURITY_HSTS_MAX_AGE', 'SECURITY_HSTS_INCLUDE_SUBDOMAINS'];
        $previous = [];

        foreach ($keys as $key) {
            $previous[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            unset($_ENV[$key], $_SERVER[$key]);
        }
        foreach ($env as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        try {
            return require config_path('security.php');
        } finally {
            foreach ($previous as $key => [$fromEnv, $fromServer]) {
                unset($_ENV[$key], $_SERVER[$key]);
                if ($fromEnv !== null) {
                    $_ENV[$key] = $fromEnv;
                }
                if ($fromServer !== null) {
                    $_SERVER[$key] = $fromServer;
                }
            }
        }
    }

    public function test_the_defaults_are_the_secure_ones(): void
    {
        $hsts = $this->securityConfig([])['hsts'];

        $this->assertSame(['enabled' => true, 'max_age' => 31536000, 'include_subdomains' => false], $hsts);
    }

    public function test_the_config_file_reads_valid_values(): void
    {
        $hsts = $this->securityConfig(['SECURITY_HSTS_ENABLED' => 'false', 'SECURITY_HSTS_MAX_AGE' => '600', 'SECURITY_HSTS_INCLUDE_SUBDOMAINS' => 'true'])['hsts'];

        $this->assertSame(['enabled' => false, 'max_age' => 600, 'include_subdomains' => true], $hsts);
    }

    public function test_the_config_file_survives_typos_with_the_secure_defaults(): void
    {
        $hsts = $this->securityConfig(['SECURITY_HSTS_ENABLED' => 'flase', 'SECURITY_HSTS_MAX_AGE' => 'abc', 'SECURITY_HSTS_INCLUDE_SUBDOMAINS' => 'ture'])['hsts'];

        $this->assertTrue($hsts['enabled'], 'A typo must not switch HSTS off.');
        $this->assertSame(31536000, $hsts['max_age'], 'A typo must not make the age 0.');
        $this->assertFalse($hsts['include_subdomains'], 'A typo must not widen HSTS to every subdomain.');
    }

    /** @return array<string, array{mixed, bool}> */
    public static function enabledValues(): array
    {
        return [
            'true' => [true, true], 'false' => [false, false], 'string true' => ['true', true], 'string false' => ['false', false],
            'off' => ['off', false], 'no' => ['no', false], '0' => ['0', false], '1' => ['1', true], 'on' => ['ON', true],
            'typo' => ['flase', true], 'garbage' => ['maybe', true], 'empty' => ['', true], 'blank' => ['  ', true], 'null' => [null, true],
        ];
    }

    #[DataProvider('enabledValues')]
    public function test_enabled(mixed $value, bool $expected): void
    {
        $this->assertSame($expected, HstsSettings::enabled($value));
    }

    /** @return array<string, array{mixed, int}> */
    public static function maxAgeValues(): array
    {
        return [
            'default' => [null, 31536000], 'digits' => ['600', 600], 'padded' => [' 600 ', 600], 'int' => [600, 600],
            'zero is on purpose' => ['0', 0], 'zero int' => [0, 0],
            'letters' => ['abc', 31536000], 'unit' => ['10s', 31536000], 'negative' => ['-5', 31536000], 'negative int' => [-5, 31536000],
            'float' => ['1.5', 31536000], 'empty' => ['', 31536000], 'bool' => [true, 31536000],
        ];
    }

    #[DataProvider('maxAgeValues')]
    public function test_max_age(mixed $value, int $expected): void
    {
        $this->assertSame($expected, HstsSettings::maxAge($value));
    }

    public function test_include_subdomains_defaults_to_off_for_anything_unrecognised(): void
    {
        $this->assertTrue(HstsSettings::includeSubdomains('true'));
        $this->assertFalse(HstsSettings::includeSubdomains('false'));
        $this->assertFalse(HstsSettings::includeSubdomains('ture'));
        $this->assertFalse(HstsSettings::includeSubdomains(''));
        $this->assertFalse(HstsSettings::includeSubdomains(null));
    }
}
