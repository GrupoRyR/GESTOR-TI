<?php

namespace Tests\Unit;

use App\Mail\Reply\HeaderAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * check() tells a TRANSIENT verdict (`dmarc=temperror`: the receiving server could not look the policy up just now) from
 * a real failure. Only `pass` accepts; temperror is the one non-pass that is not final, and every other verdict stays a
 * failure, exactly as passes() always judged it.
 */
class HeaderAuthenticationVerdictTest extends TestCase
{
    private const FROM = 'ana@segurex.com';

    private const PASS = 'spf=pass smtp.mailfrom=segurex.com; dkim=pass header.d=segurex.com; dmarc=pass action=none header.from=segurex.com';

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function dmarcValues(): array
    {
        $fail = HeaderAuthentication::FAIL;

        return [
            'pass' => ['pass', HeaderAuthentication::PASS],
            'PASS upper case' => ['PASS', HeaderAuthentication::PASS],
            'temperror' => ['temperror', HeaderAuthentication::TEMPERROR],
            'TempError mixed case' => ['TempError', HeaderAuthentication::TEMPERROR],
            'permerror' => ['permerror', $fail],
            'fail' => ['fail', $fail],
            'none' => ['none', $fail],
            'bestguesspass' => ['bestguesspass', $fail],
            'quarantine' => ['quarantine', $fail],
            'reject' => ['reject', $fail],
            'softfail' => ['softfail', $fail],
            'neutral' => ['neutral', $fail],
            'policy' => ['policy', $fail],
            'temperror with a suffix' => ['temperrors', $fail],
            'a prefix of temperror' => ['temp', $fail],
            'empty value' => ['', $fail],
        ];
    }

    #[DataProvider('dmarcValues')]
    public function test_every_dmarc_value_has_its_verdict(string $value, string $expected): void
    {
        $headers = ['authentication-results' => ["mx.segurex.com; dmarc=$value header.from=segurex.com"]];

        $this->assertSame($expected, HeaderAuthentication::check($headers, self::FROM));
        $this->assertSame($expected === HeaderAuthentication::PASS, HeaderAuthentication::passes($headers, self::FROM));
    }

    public function test_a_temperror_never_accepts(): void
    {
        $this->assertFalse(HeaderAuthentication::passes(['authentication-results' => ['dmarc=temperror header.from=segurex.com']], self::FROM));
    }

    /**
     * @return array<string, array{0: array<string, list<string>>, 1: string}>
     */
    public static function mixed(): array
    {
        $pass = self::PASS;

        return [
            'a pass and a temperror in one header' => [['authentication-results' => ['dmarc=pass header.from=segurex.com; dmarc=temperror header.from=segurex.com']], HeaderAuthentication::TEMPERROR],
            'a temperror and a pass in one header' => [['authentication-results' => ['dmarc=temperror header.from=segurex.com; dmarc=pass header.from=segurex.com']], HeaderAuthentication::TEMPERROR],
            'the topmost header passes, another one is temperror' => [['authentication-results' => [$pass, 'dmarc=temperror header.from=segurex.com']], HeaderAuthentication::TEMPERROR],
            'the topmost header is temperror, another one passes' => [['authentication-results' => ['dmarc=temperror header.from=segurex.com', $pass]], HeaderAuthentication::TEMPERROR],
            'a temperror and a fail in one header' => [['authentication-results' => ['dmarc=temperror header.from=segurex.com; dmarc=fail header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a fail and a temperror in one header' => [['authentication-results' => ['dmarc=fail header.from=segurex.com; dmarc=temperror header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a temperror and a fail in two headers' => [['authentication-results' => ['dmarc=temperror header.from=segurex.com', 'dmarc=fail header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a fail and a temperror in two headers' => [['authentication-results' => ['dmarc=fail header.from=segurex.com', 'dmarc=temperror header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a none and a temperror in one header' => [['authentication-results' => ['dmarc=none header.from=segurex.com; dmarc=temperror header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a temperror and a none in one header' => [['authentication-results' => ['dmarc=temperror header.from=segurex.com; dmarc=none header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a none and a temperror in two headers' => [['authentication-results' => ['dmarc=none header.from=segurex.com', 'dmarc=temperror header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a temperror and a none in two headers' => [['authentication-results' => ['dmarc=temperror header.from=segurex.com', 'dmarc=none header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a pass, a none and a temperror' => [['authentication-results' => ['dmarc=pass header.from=segurex.com; dmarc=none header.from=segurex.com; dmarc=temperror header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a temperror and a bestguesspass' => [['authentication-results' => ['dmarc=temperror header.from=segurex.com; dmarc=bestguesspass header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a temperror and a permerror' => [['authentication-results' => ['dmarc=temperror header.from=segurex.com; dmarc=permerror header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a temperror and a pass for another domain' => [['authentication-results' => ['dmarc=temperror header.from=segurex.com; dmarc=pass header.from=evil.example']], HeaderAuthentication::FAIL],
            'a temperror next to an unterminated quote' => [['authentication-results' => ['dmarc=temperror header.from=segurex.com; smtp.mailfrom="oops']], HeaderAuthentication::FAIL],
            'a temperror next to a stray parenthesis' => [['authentication-results' => ['dmarc=temperror header.from=segurex.com); spf=pass']], HeaderAuthentication::FAIL],
            'a temperror hidden in a quoted value' => [['authentication-results' => ['spf=pass smtp.mailfrom="x; dmarc=temperror"; dmarc=fail header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a temperror hidden in a comment' => [['authentication-results' => ['spf=fail (note; dmarc=temperror); dmarc=none header.from=segurex.com']], HeaderAuthentication::FAIL],
            'a temperror inside another clause value is not a verdict' => [['authentication-results' => ['spf=pass smtp.mailfrom=a.dmarc=temperror; dmarc=pass header.from=segurex.com']], HeaderAuthentication::PASS],
            'a temperror that is not the verdict of the DMARC clause' => [['authentication-results' => ['spf=temperror; dkim=temperror; dmarc=pass header.from=segurex.com']], HeaderAuthentication::PASS],
            'internal mail wins over a temperror' => [['x-ms-exchange-organization-authas' => ['Internal'], 'authentication-results' => ['dmarc=temperror header.from=segurex.com']], HeaderAuthentication::PASS],
            'a temperror without any authas stays temperror' => [['x-ms-exchange-organization-authas' => ['Anonymous'], 'authentication-results' => ['dmarc=temperror header.from=segurex.com']], HeaderAuthentication::TEMPERROR],
            'no authentication headers at all' => [[], HeaderAuthentication::FAIL],
            'an authentication header without any dmarc clause' => [['authentication-results' => ['spf=pass; dkim=pass; compauth=pass reason=100']], HeaderAuthentication::FAIL],
            'a dmarc-free topmost header and a pass below it' => [['authentication-results' => ['spf=pass', 'dmarc=pass header.from=segurex.com']], HeaderAuthentication::FAIL],
        ];
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    #[DataProvider('mixed')]
    public function test_mixed_headers_are_judged_with_the_strictest_verdict(array $headers, string $expected): void
    {
        $this->assertSame($expected, HeaderAuthentication::check($headers, self::FROM));
        $this->assertSame($expected === HeaderAuthentication::PASS, HeaderAuthentication::passes($headers, self::FROM));
    }

    public function test_a_temperror_still_needs_a_from_address(): void
    {
        $headers = ['authentication-results' => ['dmarc=temperror header.from=segurex.com']];

        $this->assertSame(HeaderAuthentication::FAIL, HeaderAuthentication::check($headers, null));
    }
}
