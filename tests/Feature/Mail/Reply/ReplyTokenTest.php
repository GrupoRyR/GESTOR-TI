<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Reply\ReplyToken;
use App\Mail\Reply\ReplyTokenConfigurationException;
use App\Mail\Support\MailAddress;
use App\Models\TrackedApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReplyTokenTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '0123456789abcdef';

    private function expected(int $appId, string $email, string $rawKey): string
    {
        $key = hash_hkdf('sha256', $rawKey, 32, 'tracker-reply-token');

        return substr(hash_hmac('sha256', $appId.'|'.strtolower(trim($email)).'|reply-v1', $key), 0, 16);
    }

    // --- for() / verify() -----------------------------------------------------

    public function test_the_token_is_16_hex_characters_and_deterministic(): void
    {
        $token = ReplyToken::for(24, 'ana@example.test');

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $token);
        $this->assertSame($token, ReplyToken::for(24, 'ana@example.test'));
    }

    public function test_the_token_matches_an_independent_computation_with_a_base64_key(): void
    {
        $raw = random_bytes(32);
        config(['app.key' => 'base64:'.base64_encode($raw)]);

        $this->assertSame($this->expected(24, 'ana@example.test', $raw), ReplyToken::for(24, 'ana@example.test'));
    }

    public function test_a_plain_key_without_the_base64_prefix_is_used_as_it_is(): void
    {
        config(['app.key' => 'a-plain-text-application-key-32by']);

        $this->assertSame(
            $this->expected(24, 'ana@example.test', 'a-plain-text-application-key-32by'),
            ReplyToken::for(24, 'ana@example.test'),
        );
    }

    public function test_the_token_differs_per_app_and_per_address(): void
    {
        $base = ReplyToken::for(24, 'ana@example.test');

        $this->assertNotSame($base, ReplyToken::for(25, 'ana@example.test'));
        $this->assertNotSame($base, ReplyToken::for(24, 'bob@example.test'));
    }

    public function test_the_address_is_case_insensitive_and_trimmed(): void
    {
        $this->assertSame(
            ReplyToken::for(24, 'ana@example.test'),
            ReplyToken::for(24, "  Ana@Example.TEST \n"),
        );
    }

    public function test_the_token_uses_the_one_shared_address_normalizer(): void
    {
        $this->assertSame('ana@segurex.test', MailAddress::normalize("  Ana@SEGUREX.test\n"));
        $this->assertSame('áñ@segurex.test', MailAddress::normalize('ÁÑ@Segurex.TEST'));
        $this->assertSame(ReplyToken::for(24, 'ÁNA@segurex.test'), ReplyToken::for(24, 'áNA@SEGUREX.test'));
        // Plus-addressing and a trailing dot are different addresses: they fail closed.
        $this->assertNotSame(ReplyToken::for(24, 'ana@segurex.test'), ReplyToken::for(24, 'ana+x@segurex.test'));
        $this->assertNotSame(ReplyToken::for(24, 'ana@segurex.test'), ReplyToken::for(24, 'ana@segurex.test.'));
    }

    public function test_an_app_model_and_its_id_give_the_same_token(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-24']);

        $this->assertSame(ReplyToken::for($app->id, 'ana@example.test'), ReplyToken::for($app, 'ana@example.test'));
    }

    public function test_verify_accepts_the_right_token_for_the_right_app_and_address(): void
    {
        $token = ReplyToken::for(24, 'ana@example.test');

        $this->assertTrue(ReplyToken::verify(24, 'ana@example.test', $token));
        $this->assertTrue(ReplyToken::verify(24, 'ANA@example.test', $token));
    }

    public function test_verify_refuses_a_tampered_token_a_wrong_address_and_a_wrong_app(): void
    {
        $token = ReplyToken::for(24, 'ana@example.test');
        $tampered = ($token[0] === 'a' ? 'b' : 'a').substr($token, 1);

        $this->assertFalse(ReplyToken::verify(24, 'ana@example.test', $tampered));
        $this->assertFalse(ReplyToken::verify(24, 'mallory@example.test', $token));
        $this->assertFalse(ReplyToken::verify(25, 'ana@example.test', $token));
    }

    #[DataProvider('badTokens')]
    public function test_verify_refuses_tokens_of_the_wrong_shape(string $candidate): void
    {
        $this->assertFalse(ReplyToken::verify(24, 'ana@example.test', $candidate));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function badTokens(): array
    {
        return [
            'empty' => [''],
            'too short' => ['0123456789abcde'],
            'too long' => ['0123456789abcdef0'],
            'not hex' => ['zzzzzzzzzzzzzzzz'],
            'whitespace' => [' 0123456789abcdef'],
        ];
    }

    public function test_verify_compares_in_constant_time(): void
    {
        $source = (string) file_get_contents(app_path('Mail/Reply/ReplyToken.php'));

        $this->assertStringContainsString('hash_equals(', $source);
        $this->assertStringNotContainsString('=== $token', $source);
    }

    // --- tag() ----------------------------------------------------------------

    public function test_the_tag_is_the_code_and_the_token_between_square_brackets(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-24']);

        $this->assertSame('[#APP-24-'.ReplyToken::for($app, 'ana@example.test').']', ReplyToken::tag($app, 'ana@example.test'));
    }

    public function test_a_tag_for_a_code_that_could_not_be_parsed_back_is_refused(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'LEGACY-12345']);

        $this->assertFalse(ReplyToken::canTag('LEGACY-12345'));
        $this->assertTrue(ReplyToken::canTag('APP-24'));

        $this->expectException(InvalidArgumentException::class);
        ReplyToken::tag($app, 'ana@example.test');
    }

    // --- parse() --------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: array{0: string, 1: string}}>
     */
    public static function parseable(): array
    {
        $t = self::TOKEN;

        return [
            'bare tag' => ["[#APP-24-$t]", ['APP-24', $t]],
            'after the title' => ["Nueva aplicación APP-24 · Gestor [#APP-24-$t]", ['APP-24', $t]],
            'RE prefix' => ["RE: Nueva aplicación APP-24 · Gestor [#APP-24-$t]", ['APP-24', $t]],
            'RV prefix (Outlook es)' => ["RV: Nueva aplicación APP-24 [#APP-24-$t]", ['APP-24', $t]],
            'FW prefix' => ["FW: Nueva aplicación APP-24 [#APP-24-$t]", ['APP-24', $t]],
            'stacked prefixes' => ["RE: RV: FW: RE: x [#APP-24-$t]", ['APP-24', $t]],
            'text after the tag' => ["[#APP-24-$t] (externo)", ['APP-24', $t]],
            'no spaces around' => ["Re:[#APP-24-$t]gracias", ['APP-24', $t]],
            'two letter code, one digit' => ["[#AB-1-$t]", ['AB-1', $t]],
            'four letter code, three digits' => ["[#ABCD-123-$t]", ['ABCD-123', $t]],
        ];
    }

    /**
     * @param  array{0: string, 1: string}  $expected
     */
    #[DataProvider('parseable')]
    public function test_parse_finds_the_tag(string $subject, array $expected): void
    {
        $this->assertSame($expected, ReplyToken::parse($subject));
    }

    public function test_parse_picks_the_last_well_formed_tag(): void
    {
        $first = '[#APP-01-aaaaaaaaaaaaaaaa]';
        $second = '[#APP-02-bbbbbbbbbbbbbbbb]';

        $this->assertSame(['APP-02', 'bbbbbbbbbbbbbbbb'], ReplyToken::parse("RE: x $first y $second"));
    }

    public function test_parse_skips_a_malformed_last_tag_and_returns_the_last_valid_one(): void
    {
        $this->assertSame(
            ['APP-01', 'aaaaaaaaaaaaaaaa'],
            ReplyToken::parse('[#APP-01-aaaaaaaaaaaaaaaa] and [#APP-02-BBBBBBBBBBBBBBBB]'),
        );
    }

    #[DataProvider('unparseable')]
    public function test_parse_rejects_malformed_tags(string $subject): void
    {
        $this->assertNull(ReplyToken::parse($subject));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unparseable(): array
    {
        return [
            'empty subject' => [''],
            'no tag' => ['Nueva aplicación APP-24'],
            'token one char short' => ['[#APP-24-0123456789abcde]'],
            'token one char long' => ['[#APP-24-0123456789abcdef0]'],
            'uppercase hex' => ['[#APP-24-0123456789ABCDEF]'],
            'non hex' => ['[#APP-24-0123456789abcdeg]'],
            'missing opening bracket' => ['#APP-24-0123456789abcdef]'],
            'missing closing bracket' => ['[#APP-24-0123456789abcdef'],
            'round brackets' => ['(#APP-24-0123456789abcdef)'],
            'missing hash' => ['[APP-24-0123456789abcdef]'],
            'lowercase code' => ['[#app-24-0123456789abcdef]'],
            'one letter code' => ['[#A-24-0123456789abcdef]'],
            'five letter code' => ['[#ABCDE-24-0123456789abcdef]'],
            'four digit number' => ['[#APP-2400-0123456789abcdef]'],
            'no number' => ['[#APP--0123456789abcdef]'],
            'newline inside the tag' => ["[#APP-24-\n0123456789abcdef]"],
            'newline before the bracket' => ["[#APP-24-0123456789abcdef\n]"],
            'space inside the tag' => ['[#APP-24- 0123456789abcdef]'],
            'unicode digits' => ["[#APP-\u{0664}\u{0662}-0123456789abcdef]"],
        ];
    }

    // --- key handling ---------------------------------------------------------

    #[DataProvider('missingKeys')]
    public function test_a_missing_app_key_fails_closed(mixed $key): void
    {
        config(['app.key' => $key]);

        $this->expectException(ReplyTokenConfigurationException::class);
        ReplyToken::for(24, 'ana@example.test');
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function missingKeys(): array
    {
        return ['null' => [null], 'empty' => [''], 'spaces' => ['   '], 'empty base64' => ['base64:'], 'broken base64' => ['base64:%%%not base64%%%']];
    }

    public function test_verify_fails_closed_without_a_key_instead_of_accepting(): void
    {
        $token = ReplyToken::for(24, 'ana@example.test');
        config(['app.key' => '']);

        $this->expectException(ReplyTokenConfigurationException::class);
        ReplyToken::verify(24, 'ana@example.test', $token);
    }

    public function test_rotating_the_app_key_invalidates_outstanding_tags(): void
    {
        $token = ReplyToken::for(24, 'ana@example.test');
        $this->assertTrue(ReplyToken::verify(24, 'ana@example.test', $token));

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->assertFalse(ReplyToken::verify(24, 'ana@example.test', $token));
    }

    public function test_parse_needs_no_key(): void
    {
        config(['app.key' => '']);

        $this->assertSame(['APP-24', self::TOKEN], ReplyToken::parse('[#APP-24-'.self::TOKEN.']'));
    }
}
