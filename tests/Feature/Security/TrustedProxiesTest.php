<?php

namespace Tests\Feature\Security;

use App\Support\Hardening\TrustedProxies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\TestCase;

/**
 * TRUSTED_PROXIES: empty trusts nobody (the default), "*" trusts the caller, a list trusts those addresses or ranges.
 * This decides which client IP the per-IP sign-in throttle sees and whether a forwarded https counts.
 */
class TrustedProxiesTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;

    private const PROXY = '10.0.0.5';

    private const CLIENT = '203.0.113.9';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Route::get('/_whoami', fn () => response()->json(['ip' => request()->ip(), 'secure' => request()->isSecure()]));
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    /** What the app sees for a request that reaches it from the proxy and was forwarded from the client. */
    private function seen(string $forwardedFor = self::CLIENT, string $proto = 'https'): array
    {
        $seen = $this->withServerVariables(['REMOTE_ADDR' => self::PROXY])
            ->withHeaders(['X-Forwarded-For' => $forwardedFor, 'X-Forwarded-Proto' => $proto])
            ->get('http://localhost/_whoami')->assertOk()->json();

        return ['ip' => $seen['ip'], 'secure' => $seen['secure']];
    }

    public function test_by_default_nobody_is_trusted(): void
    {
        config(['security.trusted_proxies' => null]);

        $this->assertSame(['ip' => self::PROXY, 'secure' => false], $this->seen());
    }

    public function test_an_empty_value_trusts_nobody(): void
    {
        config(['security.trusted_proxies' => '']);
        $this->assertSame(['ip' => self::PROXY, 'secure' => false], $this->seen());

        config(['security.trusted_proxies' => ' , ,']);
        $this->assertSame(['ip' => self::PROXY, 'secure' => false], $this->seen());
    }

    public function test_a_list_trusts_only_those_addresses(): void
    {
        config(['security.trusted_proxies' => '192.168.1.1, '.self::PROXY]);
        $this->assertSame(['ip' => self::CLIENT, 'secure' => true], $this->seen());

        config(['security.trusted_proxies' => '192.168.1.1,192.168.1.2']);
        $this->assertSame(['ip' => self::PROXY, 'secure' => false], $this->seen(), 'A proxy that is not listed must not be believed.');
    }

    public function test_a_cidr_range_is_accepted(): void
    {
        config(['security.trusted_proxies' => '10.0.0.0/24']);
        $this->assertSame(['ip' => self::CLIENT, 'secure' => true], $this->seen());

        config(['security.trusted_proxies' => '10.0.1.0/24']);
        $this->assertSame(['ip' => self::PROXY, 'secure' => false], $this->seen());
    }

    public function test_a_star_trusts_the_calling_proxy(): void
    {
        config(['security.trusted_proxies' => '*']);

        $this->assertSame(['ip' => self::CLIENT, 'secure' => true], $this->seen());
    }

    public function test_invalid_entries_are_ignored_and_never_widen_the_trust(): void
    {
        config(['security.trusted_proxies' => 'not-an-ip, 10.0.0.0/99, 0.0.0.0/0x, 300.1.1.1']);

        $this->assertSame(['ip' => self::PROXY, 'secure' => false], $this->seen());
    }

    public function test_a_request_that_does_not_come_from_a_proxy_cannot_spoof_its_address(): void
    {
        config(['security.trusted_proxies' => '10.0.0.0/24']);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeaders(['X-Forwarded-For' => '1.2.3.4', 'X-Forwarded-Proto' => 'https'])
            ->get('http://localhost/_whoami')->assertOk()->json();

        $this->assertSame(['ip' => '198.51.100.7', 'secure' => false], $response);
    }

    public function test_the_sign_in_throttle_counts_per_client_only_when_the_proxy_is_trusted(): void
    {
        config(['security.trusted_proxies' => null]);
        foreach (range(1, 20) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => self::PROXY])->withHeaders(['X-Forwarded-For' => "203.0.113.{$i}"])
                ->get('/auth/microsoft/callback')->assertRedirect();
        }
        $this->withServerVariables(['REMOTE_ADDR' => self::PROXY])->withHeaders(['X-Forwarded-For' => '203.0.113.99'])
            ->get('/auth/microsoft/callback')->assertStatus(429);
    }

    public function test_behind_a_trusted_proxy_each_client_has_its_own_throttle_bucket(): void
    {
        config(['security.trusted_proxies' => self::PROXY]);
        foreach (range(1, 21) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => self::PROXY])->withHeaders(['X-Forwarded-For' => "203.0.113.{$i}"])
                ->get('/auth/microsoft/callback')->assertRedirect();
        }
    }

    public function test_hsts_works_behind_a_trusted_proxy_that_forwards_https(): void
    {
        config(['app.env' => 'production', 'security.trusted_proxies' => self::PROXY]);

        $this->withServerVariables(['REMOTE_ADDR' => self::PROXY])->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');

        config(['security.trusted_proxies' => null]);
        $this->withServerVariables(['REMOTE_ADDR' => self::PROXY])->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_the_parser(): void
    {
        $this->assertSame([], TrustedProxies::parse(null));
        $this->assertSame([], TrustedProxies::parse(''));
        $this->assertSame('*', TrustedProxies::parse('*'));
        $this->assertSame('*', TrustedProxies::parse(' 10.0.0.1 , * '));
        $this->assertSame(['10.0.0.1', '10.0.0.0/8', '2001:db8::/32', '::1'], TrustedProxies::parse('10.0.0.1, 10.0.0.0/8,,2001:db8::/32 ,::1'));
        $this->assertSame([], TrustedProxies::parse('nope, 10.0.0.0/33, 1.2.3.4/-1, ::1/129, 10.0.0.0/8/8'));
        $this->assertSame(['nope', '10.0.0.0/33'], TrustedProxies::invalid('10.0.0.1, nope, 10.0.0.0/33, *'));
        $this->assertSame([], TrustedProxies::invalid('*'));
    }
}
