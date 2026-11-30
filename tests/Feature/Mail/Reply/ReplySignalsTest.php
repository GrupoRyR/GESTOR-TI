<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Graph\InboundEnvelope;
use App\Mail\Reply\AutoReplyDetector;
use App\Mail\Reply\HeaderAuthentication;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The two header readers: "is this an automatic message?" and "did the receiving server vouch for the sender?".
 */
class ReplySignalsTest extends TestCase
{
    /**
     * @param  array<string, list<string>>  $headers
     */
    private function envelope(array $headers = [], string $subject = 'RE: Nueva aplicación APP-24', string $from = 'ana@segurex.test'): InboundEnvelope
    {
        return new InboundEnvelope('g1', '<m1@x.test>', $subject, $from, $from, CarbonImmutable::now(), 'Hola', false, $headers);
    }

    // --- automatic mail ------------------------------------------------------------

    /**
     * @return array<string, array{0: array<string, list<string>>}>
     */
    public static function automaticHeaders(): array
    {
        return [
            'auto-submitted auto-replied' => [['auto-submitted' => ['auto-replied']]],
            'auto-submitted auto-generated' => [['auto-submitted' => ['auto-generated']]],
            'auto-submitted upper case' => [['auto-submitted' => ['Auto-Replied (vacation)']]],
            'x-auto-response-suppress' => [['x-auto-response-suppress' => ['All']]],
            'precedence bulk' => [['precedence' => ['bulk']]],
            'precedence junk' => [['precedence' => ['junk']]],
            'precedence list' => [['precedence' => ['List']]],
            'precedence auto_reply' => [['precedence' => ['auto_reply']]],
            'x-autoreply' => [['x-autoreply' => ['yes']]],
            'x-autorespond' => [['x-autorespond' => ['yes']]],
            'list-id' => [['list-id' => ['<news.example.test>']]],
            'list-unsubscribe' => [['list-unsubscribe' => ['<mailto:u@example.test>']]],
            'empty return-path' => [['return-path' => ['<>']]],
            'delivery report content type' => [['content-type' => ['multipart/report; report-type=delivery-status; boundary="x"']]],
            'delivery status report type' => [['content-type' => ['text/plain; Report-Type=delivery-status']]],
        ];
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    #[DataProvider('automaticHeaders')]
    public function test_automatic_header_signals_are_detected(array $headers): void
    {
        $this->assertNotNull(AutoReplyDetector::detect($this->envelope($headers)));
    }

    /**
     * @return array<string, array{0: array<string, list<string>>}>
     */
    public static function humanHeaders(): array
    {
        return [
            'no headers' => [[]],
            'auto-submitted no' => [['auto-submitted' => ['no']]],
            'auto-submitted No with spaces' => [['auto-submitted' => ['  No ']]],
            'precedence first-class' => [['precedence' => ['first-class']]],
            'normal return-path' => [['return-path' => ['<ana@segurex.test>']]],
            'plain content type' => [['content-type' => ['text/plain; charset="utf-8"']]],
            'multipart mixed' => [['content-type' => ['multipart/mixed; boundary="x"']]],
            'authentication results' => [['authentication-results' => ['spf=pass; dmarc=pass']]],
        ];
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    #[DataProvider('humanHeaders')]
    public function test_ordinary_human_mail_is_not_flagged(array $headers): void
    {
        $this->assertNull(AutoReplyDetector::detect($this->envelope($headers)));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function automaticSubjects(): array
    {
        return [
            'automatic reply' => ['Automatic reply: RE: Nueva aplicación APP-24'],
            'respuesta automática' => ['Respuesta automática: Nueva aplicación APP-24'],
            'respuesta automatica without accent' => ['Respuesta automatica: x'],
            'autoreply' => ['Autoreply: x'],
            'out of office' => ['Out of Office: x'],
            'fuera de la oficina' => ['Fuera de la oficina: x'],
            'undeliverable' => ['Undeliverable: Nueva aplicación APP-24'],
            'no se puede entregar' => ['No se puede entregar: Nueva aplicación'],
            'delivery status notification' => ['Delivery Status Notification (Failure)'],
            'mail delivery failed' => ['Mail delivery failed: returning message to sender'],
            'returned mail' => ['Returned mail: see transcript for details'],
            'non remis' => ['Non remis : x'],
            'after RE:' => ['RE: Automatic reply: x'],
            'after RV: and FW:' => ['RV: FW: Respuesta automática: x'],
            'lower case' => ['out of office until monday'],
        ];
    }

    #[DataProvider('automaticSubjects')]
    public function test_automatic_subject_prefixes_are_detected(string $subject): void
    {
        $this->assertNotNull(AutoReplyDetector::detect($this->envelope([], $subject)));
    }

    public function test_the_words_in_the_middle_of_a_normal_subject_do_not_count(): void
    {
        foreach (['RE: Nueva aplicación APP-24 · Respuesta automática de facturas', 'RE: Nueva aplicación APP-24 · Fuera de la oficina [#APP-24-0123456789abcdef]'] as $subject) {
            $this->assertNull(AutoReplyDetector::detect($this->envelope([], $subject)), $subject);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function mailerSenders(): array
    {
        return [
            'mailer-daemon' => ['mailer-daemon@example.test'],
            'MAILER-DAEMON upper' => ['MAILER-DAEMON@example.test'],
            'postmaster' => ['postmaster@example.test'],
        ];
    }

    #[DataProvider('mailerSenders')]
    public function test_a_mailer_daemon_sender_is_detected(string $from): void
    {
        $this->assertNotNull(AutoReplyDetector::detect($this->envelope([], 'RE: x', $from)));
    }

    public function test_a_person_called_postmaster_in_the_middle_of_the_address_is_not_flagged(): void
    {
        $this->assertNull(AutoReplyDetector::detect($this->envelope([], 'RE: x', 'ana.postmaster@example.test')));
    }

    // --- authentication --------------------------------------------------------------

    private const EXCHANGE = 'spf=pass (sender IP is 203.0.113.9) smtp.mailfrom=segurex.com; dkim=pass (signature was verified) header.d=segurex.com; dmarc=pass action=none header.from=segurex.com; compauth=pass reason=100';

    /**
     * @return array<string, array{0: array<string, list<string>>, 1: bool}>
     */
    public static function authentication(): array
    {
        return [
            'realistic Exchange header' => [['authentication-results' => [self::EXCHANGE]], true],
            'dmarc pass with an authserv-id in front' => [['authentication-results' => ['mx.segurex.com; spf=pass; dmarc=pass header.from=segurex.com']], true],
            'upper case' => [['authentication-results' => ['DMARC=PASS HEADER.FROM=SEGUREX.COM']], true],
            'an escaped quote inside a quoted value' => [['authentication-results' => ['spf=pass smtp.mailfrom="a\\"b"; dmarc=pass header.from=segurex.com']], true],
            'a comment containing a quoted-pair parenthesis' => [['authentication-results' => ['spf=pass (note \\) still a comment); dmarc=pass header.from=segurex.com']], true],
            'a nested comment that is balanced' => [['authentication-results' => ['spf=pass (a (b) c); dmarc=pass header.from=segurex.com']], true],
            'a trailing dot in header.from' => [['authentication-results' => ['dmarc=pass header.from=segurex.com.']], true],
            'internal' => [['x-ms-exchange-organization-authas' => ['Internal']], true],
            'internal with spaces' => [['x-ms-exchange-organization-authas' => ['  internal ']], true],
            'internal repeated' => [['x-ms-exchange-organization-authas' => ['Internal', 'internal']], true],
            'compauth pass alone' => [['authentication-results' => ['spf=none; dkim=none; compauth=pass reason=100']], false],
            'dmarc fail with an implicit compauth pass' => [['authentication-results' => ['spf=fail; dkim=none; dmarc=fail action=none header.from=segurex.com; compauth=pass reason=701']], false],
            'dmarc none' => [['authentication-results' => ['dmarc=none header.from=segurex.com']], false],
            'dmarc bestguesspass' => [['authentication-results' => ['dmarc=bestguesspass header.from=segurex.com']], false],
            'pass as part of a longer word' => [['authentication-results' => ['dmarc=passthrough header.from=segurex.com']], false],
            'dmarc as part of a longer name' => [['authentication-results' => ['x-dmarc=pass header.from=segurex.com']], false],
            'dmarc inside another clause value' => [['authentication-results' => ['spf=pass smtp.mailfrom=a.dmarc=pass header.from=segurex.com']], false],
            'dmarc=pass inside a quoted value' => [['authentication-results' => ['spf=pass smtp.mailfrom="x; dmarc=pass header.from=segurex.com"; dmarc=fail header.from=segurex.com']], false],
            'dmarc=pass inside an escaped-quote value' => [['authentication-results' => ['smtp.mailfrom="a\\"; dmarc=pass header.from=segurex.com"; dmarc=fail header.from=segurex.com']], false],
            'dmarc=pass inside a comment' => [['authentication-results' => ['spf=fail (note; dmarc=pass header.from=segurex.com); dmarc=none']], false],
            'header.from of another domain' => [['authentication-results' => ['dmarc=pass action=none header.from=evil.example']], false],
            'header.from missing' => [['authentication-results' => ['dmarc=pass action=none']], false],
            'header.from of a subdomain' => [['authentication-results' => ['dmarc=pass header.from=mail.segurex.com']], false],
            'header.from that is only dots' => [['authentication-results' => ['dmarc=pass header.from=.']], false],
            'header.from inside another property name' => [['authentication-results' => ['dmarc=pass x-header.from=segurex.com']], false],
            'header.from as the tail of a dotted name' => [['authentication-results' => ['dmarc=pass smtp.header.from=segurex.com']], false],
            'header.from twice, one of them foreign' => [['authentication-results' => ['dmarc=pass header.from=segurex.com header.from=evil.example']], false],
            'a mixed dmarc fail and pass' => [['authentication-results' => ['dmarc=fail header.from=segurex.com; dmarc=pass header.from=segurex.com']], false],
            'a mixed dmarc pass and fail' => [['authentication-results' => ['dmarc=pass header.from=segurex.com; dmarc=none header.from=segurex.com']], false],
            'a mixed pass for two domains' => [['authentication-results' => ['dmarc=pass header.from=segurex.com; dmarc=pass header.from=evil.example']], false],
            // Unbalanced input must fail closed (it used to be read as if the damage did not exist).
            'a nested comment that hides a pass behind an unbalanced paren' => [['authentication-results' => ['spf=pass (a (b) ; dmarc=pass header.from=segurex.com ) smtp.mailfrom=e.com; dmarc=fail header.from=segurex.com']], false],
            'an unterminated comment' => [['authentication-results' => ['spf=pass (oops; dmarc=pass header.from=segurex.com']], false],
            'an unterminated quote' => [['authentication-results' => ['smtp.mailfrom="oops; dmarc=pass header.from=segurex.com']], false],
            'a stray closing paren' => [['authentication-results' => ['spf=pass ); dmarc=pass header.from=segurex.com']], false],
            'a stray quote after a pass' => [['authentication-results' => ['dmarc=pass header.from=segurex.com; spf=pass smtp.mailfrom="x']], false],
            'authas anonymous' => [['x-ms-exchange-organization-authas' => ['Anonymous']], false],
            'authas internal-ish' => [['x-ms-exchange-organization-authas' => ['internal-forged']], false],
            'authas empty' => [['x-ms-exchange-organization-authas' => ['']], false],
            'no headers' => [[], false],
            'unrelated headers' => [['received' => ['from a'], 'x-other' => ['dmarc=pass header.from=segurex.com']], false],
        ];
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    #[DataProvider('authentication')]
    public function test_the_verdict_is_read_from_the_receiving_servers_headers(array $headers, bool $expected): void
    {
        $this->assertSame($expected, HeaderAuthentication::passes($headers, 'ana@segurex.com'));
    }

    public function test_the_alignment_is_case_insensitive_and_compares_the_whole_domain(): void
    {
        $headers = ['authentication-results' => ['dmarc=pass header.from=SeGuReX.com']];

        $this->assertTrue(HeaderAuthentication::passes($headers, 'ANA@segurex.COM'));
        $this->assertFalse(HeaderAuthentication::passes($headers, 'ana@notsegurex.com'));
        $this->assertFalse(HeaderAuthentication::passes($headers, 'ana@segurex.com.evil.example'));
    }

    public function test_a_pass_needs_a_from_address_to_align_with(): void
    {
        $this->assertFalse(HeaderAuthentication::passes(['authentication-results' => [self::EXCHANGE]], null));
    }

    // --- several headers: nothing relies on their order for a REJECTION -----------------------------------------------------

    public function test_a_dmarc_clause_that_is_not_a_pass_in_any_authentication_results_header_rejects(): void
    {
        $this->assertFalse(HeaderAuthentication::passes(['authentication-results' => [self::EXCHANGE, 'dmarc=fail header.from=segurex.com']], 'ana@segurex.com'));
        $this->assertFalse(HeaderAuthentication::passes(['authentication-results' => [self::EXCHANGE, 'dmarc=none header.from=segurex.com']], 'ana@segurex.com'));
        $this->assertFalse(HeaderAuthentication::passes(['authentication-results' => ['spf=fail; dmarc=fail header.from=segurex.com', self::EXCHANGE]], 'ana@segurex.com'));
        // An unreadable header anywhere is a rejection too.
        $this->assertFalse(HeaderAuthentication::passes(['authentication-results' => [self::EXCHANGE, 'spf=pass (never closed']], 'ana@segurex.com'));
    }

    public function test_only_the_topmost_authentication_results_header_can_give_the_positive_signal(): void
    {
        $this->assertFalse(HeaderAuthentication::passes(['authentication-results' => ['spf=none', 'dmarc=pass header.from=segurex.com']], 'ana@segurex.com'));
        $this->assertTrue(HeaderAuthentication::passes(['authentication-results' => [self::EXCHANGE, 'dmarc=pass header.from=segurex.com', 'spf=pass']], 'ana@segurex.com'));
    }

    public function test_every_authas_value_must_be_internal(): void
    {
        $this->assertFalse(HeaderAuthentication::passes(['x-ms-exchange-organization-authas' => ['Anonymous', 'Internal']], 'ana@segurex.com'));
        $this->assertFalse(HeaderAuthentication::passes(['x-ms-exchange-organization-authas' => ['Internal', 'Anonymous']], 'ana@segurex.com'));
        $this->assertTrue(HeaderAuthentication::passes(['x-ms-exchange-organization-authas' => ['Internal', ' INTERNAL ']], 'ana@segurex.com'));
    }

    public function test_internal_mail_does_not_need_a_dmarc_verdict(): void
    {
        // A domain without a DMARC record gives dmarc=none: for mail Exchange marks as internal that is no reason to refuse.
        $this->assertTrue(HeaderAuthentication::passes([
            'x-ms-exchange-organization-authas' => ['Internal'],
            'authentication-results' => ['dmarc=none header.from=segurex.com'],
        ], 'ana@segurex.com'));
    }

    public function test_a_huge_header_is_checked_in_linear_time(): void
    {
        $start = microtime(true);
        $huge = str_repeat('spf=pass (x; ', 20000).'"'.str_repeat('; dmarc=', 20000);
        $nested = str_repeat('(', 100000).str_repeat(')', 100000);

        HeaderAuthentication::passes(['authentication-results' => [$huge, $nested]], 'ana@segurex.com');

        $this->assertLessThan(0.5, microtime(true) - $start);
    }
}
