<?php

namespace Tests\Feature\Security;

use App\Support\Hardening\SessionCookie;
use Tests\TestCase;

/**
 * The session cookie is `Secure` by default when APP_URL is https; SESSION_SECURE_COOKIE, when set, wins.
 */
class SessionCookieDefaultTest extends TestCase
{
    public function test_the_rule(): void
    {
        // [explicit SESSION_SECURE_COOKIE, APP_URL, expected]
        $cases = [
            [null, 'https://tracker.example.com', true],
            [null, 'HTTPS://tracker.example.com', true],
            [null, 'http://tracker.example.com', false],
            [null, 'http://localhost', false],
            [null, null, false],
            [null, '', false],
            [null, 'https', false],
            [null, 'httpsfoo://x', false],
            ['', 'https://tracker.example.com', true],
            ['true', 'http://localhost', true],
            ['1', 'http://localhost', true],
            ['false', 'https://tracker.example.com', false],
            ['0', 'https://tracker.example.com', false],
            ['off', 'https://tracker.example.com', false],
            [true, 'http://localhost', true],
            [false, 'https://tracker.example.com', false],
            ['nonsense', 'https://tracker.example.com', true],
        ];

        foreach ($cases as [$explicit, $url, $expected]) {
            $this->assertSame($expected, SessionCookie::secure($explicit, $url), json_encode([$explicit, $url]));
        }
    }

    /**
     * Evaluates config/session.php in a fresh PHP process whose environment is this one minus SESSION_SECURE_COOKIE and APP_URL, plus the given ones, which
     * is what the config file sees when it is loaded.
     */
    private function configuredSecure(array $env): mixed
    {
        $inherited = array_filter(getenv(), fn ($value, $key) => ! in_array($key, ['SESSION_SECURE_COOKIE', 'APP_URL'], true), ARRAY_FILTER_USE_BOTH);
        $code = 'require '.var_export(base_path('vendor/autoload.php'), true).'; new Illuminate\Foundation\Application('.var_export(base_path(), true).'); $c = require '.var_export(config_path('session.php'), true).'; echo json_encode($c["secure"]);';

        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env + $inherited);
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        proc_close($process);

        $this->assertSame('', trim($error), 'Evaluating config/session.php failed: '.$error);

        return json_decode($output, true);
    }

    public function test_config_session_secure_defaults_to_true_for_an_https_app_url(): void
    {
        $this->assertTrue($this->configuredSecure(['APP_URL' => 'https://tracker.example.com']));
    }

    public function test_config_session_secure_stays_off_for_http_and_for_a_missing_app_url(): void
    {
        $this->assertFalse($this->configuredSecure(['APP_URL' => 'http://localhost']));
        $this->assertFalse($this->configuredSecure([]));
    }

    public function test_an_explicit_session_secure_cookie_wins_in_both_directions(): void
    {
        $this->assertFalse($this->configuredSecure(['APP_URL' => 'https://tracker.example.com', 'SESSION_SECURE_COOKIE' => 'false']));
        $this->assertTrue($this->configuredSecure(['APP_URL' => 'http://localhost', 'SESSION_SECURE_COOKIE' => 'true']));
    }
}
