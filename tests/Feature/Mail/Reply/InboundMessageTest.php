<?php

namespace Tests\Feature\Mail\Reply;

use App\Models\InboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The inbound ledger: one row per mail that was looked at, so a poll that overlaps the previous one
 * never handles a message twice. It never stores a message body.
 */
class InboundMessageTest extends TestCase
{
    use RefreshDatabase;

    private function remember(string $id = '<abc@mail.example.test>', string $outcome = InboundMessage::OUTCOME_IGNORED, array $extra = []): bool
    {
        $extra += ['reason' => 'no_token', 'sender' => 'Ana@Example.test', 'subject' => 'RE: algo', 'graphId' => 'AAMkAD-1', 'commentId' => null];

        return InboundMessage::remember(
            $id,
            CarbonImmutable::parse('2026-11-05 15:00:00', 'UTC'),
            $outcome,
            $extra['reason'],
            $extra['sender'],
            $extra['subject'],
            $extra['graphId'],
            $extra['commentId'],
        );
    }

    public function test_the_table_has_exactly_the_diagnostic_columns_and_no_body(): void
    {
        $columns = Schema::getColumnListing('inbound_messages');
        sort($columns);

        $this->assertSame([
            'comment_id', 'created_at', 'graph_id', 'id', 'internet_message_id', 'outcome', 'reason',
            'received_at', 'sender', 'subject', 'updated_at',
        ], $columns);
        foreach (['body', 'body_html', 'body_text', 'content', 'preview', 'headers'] as $forbidden) {
            $this->assertFalse(Schema::hasColumn('inbound_messages', $forbidden), $forbidden);
        }
    }

    public function test_the_first_insert_is_recorded_and_returns_true(): void
    {
        $this->assertTrue($this->remember('<abc@mail.example.test>', InboundMessage::OUTCOME_COMMENTED, ['reason' => null, 'commentId' => 7]));

        $row = InboundMessage::query()->sole();
        $this->assertSame('abc@mail.example.test', $row->internet_message_id);
        $this->assertSame('commented', $row->outcome);
        $this->assertNull($row->reason);
        $this->assertSame(7, $row->comment_id);
        $this->assertSame('AAMkAD-1', $row->graph_id);
        $this->assertSame('ana@example.test', $row->sender);
        $this->assertSame('2026-11-05 15:00:00', $row->received_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_a_second_insert_of_the_same_message_returns_false_and_keeps_the_first_row(): void
    {
        $this->assertTrue($this->remember('<abc@mail.example.test>', InboundMessage::OUTCOME_COMMENTED, ['reason' => null, 'commentId' => 7]));
        $this->assertFalse($this->remember('<abc@mail.example.test>', InboundMessage::OUTCOME_ERROR, ['reason' => 'other']));

        $this->assertSame(1, InboundMessage::query()->count());
        $this->assertSame('commented', InboundMessage::query()->sole()->outcome);
    }

    public function test_message_ids_are_compared_normalized(): void
    {
        $this->assertTrue($this->remember('<ABC@Mail.Example.test>'));

        foreach (['abc@mail.example.test', '  <abc@mail.example.test>  ', '<ABC@MAIL.EXAMPLE.TEST>'] as $variant) {
            $this->assertFalse($this->remember($variant), $variant);
        }

        $this->assertSame(1, InboundMessage::query()->count());
        $this->assertSame('abc@mail.example.test', InboundMessage::normalizeMessageId(' <ABC@Mail.Example.test> '));
    }

    public function test_a_very_long_message_id_is_stored_as_a_hash_and_still_deduplicates(): void
    {
        $long = '<'.str_repeat('x', 600).'@mail.example.test>';

        $this->assertTrue($this->remember($long));
        $this->assertFalse($this->remember($long));

        $stored = InboundMessage::query()->sole()->internet_message_id;
        $this->assertLessThanOrEqual(500, strlen($stored));
        $this->assertStringStartsWith('sha256:', $stored);
    }

    public function test_the_database_itself_refuses_a_duplicate_message_id(): void
    {
        $this->remember('<abc@mail.example.test>');

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('inbound_messages')->insert([
            'internet_message_id' => 'abc@mail.example.test',
            'received_at' => '2026-11-05 15:00:00',
            'outcome' => 'ignored',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_the_subject_is_cleaned_and_truncated_for_diagnostics(): void
    {
        $dirty = "RE: Hola\r\n\tBcc: x\x00\x1B[31m\u{2028}fin ".str_repeat('ñ', 400);

        $this->remember('<s@mail.example.test>', InboundMessage::OUTCOME_IGNORED, ['subject' => $dirty]);

        $subject = InboundMessage::query()->sole()->subject;
        $this->assertSame(255, mb_strlen($subject));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $subject);
        $this->assertStringNotContainsString("\u{2028}", $subject);
        $this->assertStringStartsWith('RE: Hola Bcc: x', $subject);
    }

    public function test_the_reply_token_in_a_subject_is_masked_before_it_is_stored(): void
    {
        $this->remember('<t@mail.example.test>', InboundMessage::OUTCOME_IGNORED, ['subject' => 'RE: Nueva aplicación APP-24 · X [#APP-24-0123456789abcdef] y [#AB-1-fedcba9876543210]']);

        $subject = InboundMessage::query()->sole()->subject;

        $this->assertSame('RE: Nueva aplicación APP-24 · X [#APP-24-…] y [#AB-1-…]', $subject);
        $this->assertStringNotContainsString('0123456789abcdef', $subject);
    }

    public function test_the_key_of_a_message_falls_back_to_its_graph_id(): void
    {
        $this->assertSame('abc@x.test', InboundMessage::keyFor('<ABC@x.test>', 'G1'));
        $this->assertSame('graph:AAMk-1', InboundMessage::keyFor(null, 'AAMk-1'), 'Graph ids are case-sensitive: the fallback keeps their case.');
        $this->assertSame('graph:AAMk-1', InboundMessage::keyFor('  ', 'AAMk-1'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function bracketOnlyIds(): array
    {
        return ['empty brackets' => ['<>'], 'a space' => ['< >'], 'doubled' => ['<<>>'], 'a tab' => ["<\t>"], 'mixed' => [" \t<< >>\r\n"]];
    }

    #[DataProvider('bracketOnlyIds')]
    public function test_a_message_id_with_nothing_but_brackets_and_blanks_falls_back_to_the_graph_id(string $id): void
    {
        $this->assertSame('', InboundMessage::normalizeMessageId($id));
        $this->assertSame('graph:AAMkAD-9', InboundMessage::keyFor($id, 'AAMkAD-9'));

        $this->assertTrue($this->remember($id, InboundMessage::OUTCOME_IGNORED, ['graphId' => 'AAMkAD-9']));
        $this->assertFalse($this->remember($id, InboundMessage::OUTCOME_IGNORED, ['graphId' => 'AAMkAD-9']));
        $this->assertTrue($this->remember($id, InboundMessage::OUTCOME_IGNORED, ['graphId' => 'AAMkAD-10']), 'Another message with the same useless id is another message.');
        $this->assertEqualsCanonicalizing(['graph:AAMkAD-9', 'graph:AAMkAD-10'], InboundMessage::query()->pluck('internet_message_id')->all());
    }

    #[DataProvider('bracketOnlyIds')]
    public function test_a_message_with_neither_a_usable_message_id_nor_a_graph_id_cannot_be_recorded(string $id): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->remember($id, InboundMessage::OUTCOME_IGNORED, ['graphId' => null]);
    }

    public function test_graph_ids_that_differ_only_in_case_are_two_messages(): void
    {
        $this->assertNotSame(InboundMessage::keyFor(null, 'AAMk-Ab'), InboundMessage::keyFor(null, 'AAMk-aB'));

        $this->assertTrue($this->remember('<>', InboundMessage::OUTCOME_IGNORED, ['graphId' => 'AAMk-Ab']));
        $this->assertTrue($this->remember('<>', InboundMessage::OUTCOME_IGNORED, ['graphId' => 'AAMk-aB']));
    }

    public function test_a_graph_id_that_is_long_or_not_printable_ascii_is_hashed_like_any_other_key(): void
    {
        $long = InboundMessage::keyFor(null, str_repeat('A', 600));
        $odd = InboundMessage::keyFor(null, "AAMk\u{200B}1");

        $this->assertLessThanOrEqual(500, strlen($long));
        $this->assertMatchesRegularExpression('/\Asha256:[0-9a-f]{64}\z/', $long);
        $this->assertMatchesRegularExpression('/\Asha256:[0-9a-f]{64}\z/', $odd);
        $this->assertNotSame($odd, InboundMessage::keyFor(null, 'AAMk1'));
    }

    public function test_the_kelvin_sign_is_not_folded_to_a_k(): void
    {
        // mb_strtolower("\u{212A}") is "k": a non-ASCII letter must never fold into an ASCII id.
        $kelvin = InboundMessage::normalizeMessageId("<\u{212A}@x.test>");

        $this->assertNotSame('k@x.test', $kelvin);
        $this->assertStringStartsWith('sha256:', $kelvin);
        $this->assertTrue($this->remember('<k@x.test>'));
        $this->assertTrue($this->remember("<\u{212A}@x.test>"), 'The Kelvin sign gets its own row.');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function storedKeys(): array
    {
        // Fixed on purpose: these are the keys the ledger files rows under, as of the current rules. A change here is a change
        // of every row filed under such an id, so it must never happen by accident.
        return [
            'upper case' => ['<ABC@x.test>', 'abc@x.test'],
            'blanks and brackets' => [' <Abc.def+1@Mail.Example.test> ', 'abc.def+1@mail.example.test'],
            'plain' => ['<reply-1@mail.example.test>', 'reply-1@mail.example.test'],
            'no brackets' => ['MixedCase@Host.Test', 'mixedcase@host.test'],
            'canonical integer' => ['<0>', '0'],
            'zero width space' => ["<ab\u{200B}c@x.test>", 'sha256:b6f9d805805f401cf2ff0301fd7f101263f0f577233fbc9b807fe707ed2a735c'],
            'sharp s' => ['<straße@x.test>', 'sha256:c0557a0c3f8f7ea8c9006d052d052b03c7974ad8f9b06f99b01e3db723e8ef5a'],
            'a tab inside' => ["<a\tb@x.test>", 'sha256:9efc80a75462ea50c376b2dc2a23efc2e2cc59eddf8cfd0b9995964bd1c0f58f'],
            'too long' => ['<'.str_repeat('a', 600).'@x.test>', 'sha256:3333dfd43c51361b59cc531cd1825058ff28886e6d395cf6a9021c7bcea78487'],
            // Round 3 folds ASCII letters only (the "BC" below). An upper-case NON-ASCII letter keeps its case, and the hash is taken over it
            // (before round 3 it was lower-cased first, so these ids were filed under a different hash).
            'upper case non-ASCII letter' => ["<\u{C1}BC@x.test>", 'sha256:f0f2ab820b9441521700a892e57b5d8aff09bb5d1df324ab1857d885533818c2'],
            'upper case Greek letter' => ["<\u{3A3}@x.test>", 'sha256:b54bca1a6733555fa0455dde1544b744bbb1f2cbced5e2c6a3baf1f3d7831eb7'],
        ];
    }

    #[DataProvider('storedKeys')]
    public function test_a_message_id_is_filed_under_the_same_key_as_long_as_the_rules_do_not_change(string $id, string $expected): void
    {
        $this->assertSame($expected, InboundMessage::normalizeMessageId($id));
        $this->assertSame($expected, InboundMessage::keyFor($id, 'AAMk-ignored'));
    }

    /**
     * @return array<string, array{0: string|null, 1: string, 2: string}>
     */
    public static function fallbackKeys(): array
    {
        // When the Message-ID is missing or empty after normalization the row is filed under graph:<Graph id>. Round 3 keeps the
        // case of the Graph id (it is case-sensitive; before it was lower-cased, so two ids that differ only in case collided).
        return [
            'empty brackets' => ['<>', 'AAMkAD-AbC=', 'graph:AAMkAD-AbC='],
            'missing' => [null, 'AAMkAD-AbC=', 'graph:AAMkAD-AbC='],
            'blanks' => ['< >', ' AAMkAD-AbC= ', 'graph:AAMkAD-AbC='],
            'an id that differs only in case' => ['<>', 'aamkad-abc=', 'graph:aamkad-abc='],
            'a long Graph id' => ['<>', str_repeat('A', 600), 'sha256:157ae9f00d8398ed3d4d74afc646c466c6c75161de494efb6e4edced3062c198'],
        ];
    }

    #[DataProvider('fallbackKeys')]
    public function test_the_fallback_key_keeps_the_case_of_the_graph_id(?string $id, string $graphId, string $expected): void
    {
        $this->assertSame($expected, InboundMessage::keyFor($id, $graphId));
    }

    public function test_two_graph_ids_that_differ_only_in_case_get_two_rows(): void
    {
        $this->assertTrue($this->remember('<>', InboundMessage::OUTCOME_IGNORED, ['graphId' => 'AAMkAD-AbC=']));
        $this->assertTrue($this->remember('<>', InboundMessage::OUTCOME_IGNORED, ['graphId' => 'AAMkAD-abc=']));
        $this->assertSame(['graph:AAMkAD-AbC=', 'graph:AAMkAD-abc='], InboundMessage::query()->orderBy('internet_message_id')->pluck('internet_message_id')->all());
    }

    public function test_nullable_fields_stay_null_and_the_sender_is_bounded(): void
    {
        $this->remember('<n@mail.example.test>', InboundMessage::OUTCOME_ERROR, ['reason' => null, 'sender' => '', 'subject' => '', 'graphId' => null]);
        $this->remember('<m@mail.example.test>', InboundMessage::OUTCOME_ERROR, ['sender' => str_repeat('a', 300).'@x.test']);

        $empty = InboundMessage::query()->where('internet_message_id', 'n@mail.example.test')->sole();
        $this->assertNull($empty->sender);
        $this->assertNull($empty->subject);
        $this->assertNull($empty->graph_id);
        $this->assertSame(190, mb_strlen(InboundMessage::query()->where('internet_message_id', 'm@mail.example.test')->sole()->sender));
    }

    public function test_an_unknown_outcome_is_a_programming_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->remember('<o@mail.example.test>', 'approved');
    }

    public function test_the_reason_is_cut_to_64_characters(): void
    {
        $this->remember('<r@mail.example.test>', InboundMessage::OUTCOME_IGNORED, ['reason' => str_repeat('r', 100)]);

        $this->assertSame(64, strlen(InboundMessage::query()->sole()->reason));
    }

    public function test_the_factory_builds_a_valid_unique_row(): void
    {
        $rows = InboundMessage::factory()->count(3)->create();

        $this->assertSame(3, $rows->pluck('internet_message_id')->unique()->count());
        $this->assertContains($rows->first()->outcome, InboundMessage::OUTCOMES);
    }

    // --- keys that the database cannot confuse -------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lookalikes(): array
    {
        return [
            'accent' => ['<resumen@x.test>', '<résumen@x.test>'],
            'zero-width space' => ['<abc@x.test>', "<ab\u{200B}c@x.test>"],
            'soft hyphen' => ['<abc@x.test>', "<ab\u{00AD}c@x.test>"],
            'full-width letters' => ['<abc@x.test>', '<ａｂｃ@x.test>'],
            'cyrillic a' => ['<abc@x.test>', "<\u{0430}bc@x.test>"],
            'two non-ascii ids' => ['<é1@x.test>', '<è1@x.test>'],
            'sharp s' => ['<strasse@x.test>', '<straße@x.test>'],
        ];
    }

    #[DataProvider('lookalikes')]
    public function test_ids_that_a_case_and_accent_insensitive_collation_would_merge_never_alias(string $a, string $b): void
    {
        $this->assertNotSame(InboundMessage::normalizeMessageId($a), InboundMessage::normalizeMessageId($b));

        $this->assertTrue($this->remember($a));
        $this->assertTrue($this->remember($b), 'The second message must get its own row.');
        $this->assertSame(2, InboundMessage::query()->count());
    }

    public function test_an_id_that_is_not_printable_ascii_is_stored_as_a_deterministic_hash(): void
    {
        $id = "<ab\u{200B}c@x.test>";

        $first = InboundMessage::normalizeMessageId($id);

        $this->assertMatchesRegularExpression('/\Asha256:[0-9a-f]{64}\z/', $first);
        $this->assertSame($first, InboundMessage::normalizeMessageId($id));
        $this->assertSame($first, InboundMessage::normalizeMessageId("  <AB\u{200B}C@X.TEST>  "), 'Case and brackets are normalized before hashing.');
        $this->assertFalse($this->remember($id) && $this->remember($id));
    }

    public function test_a_printable_ascii_id_is_not_hashed(): void
    {
        $this->assertSame('abc.def+1@mail.example.test', InboundMessage::normalizeMessageId('<Abc.def+1@Mail.Example.test>'));
        $this->assertSame('graph:AAMk-1_x=', InboundMessage::keyFor(null, 'AAMk-1_x='));
    }

    public function test_control_characters_in_an_id_also_make_it_a_hash(): void
    {
        $this->assertStringStartsWith('sha256:', InboundMessage::normalizeMessageId("<a\tb@x.test>"));
        $this->assertStringStartsWith('sha256:', InboundMessage::normalizeMessageId("<a\x7Fb@x.test>"));
    }

    public function test_the_id_column_is_binary_on_mysql_and_mariadb_and_still_works_on_sqlite(): void
    {
        $migration = (string) file_get_contents(database_path('migrations/2026_11_05_000004_create_inbound_messages_table.php'));

        $this->assertStringContainsString("collation('utf8mb4_bin')", $migration);
        $this->assertStringContainsString("['mysql', 'mariadb']", $migration, 'The binary collation is applied only where it exists.');
        $this->assertTrue(Schema::hasColumn('inbound_messages', 'internet_message_id'));
    }
}
