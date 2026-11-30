<?php

namespace Tests\Feature\Mail\Reply;

use App\Jobs\SendOutboundEmail;
use App\Mail\NewApp\NewAppEmail;
use App\Mail\Outbox\Outbox;
use App\Mail\Reply\ReplyToken;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\Support\BuildsAuditFixtures;
use Tests\Support\FakesGraph;
use Tests\TestCase;

/**
 * The new-app e-mail carries a reply tag in its subject, a different one for every recipient, so a
 * reply from that exact address can be matched back to the app. The digest carries none.
 */
class NewAppReplyTagTest extends TestCase
{
    use BuildsAuditFixtures;
    use FakesGraph;
    use RefreshDatabase;

    private const EDWARD = 'elena.ramos@segurex.com';

    private const JHON = 'jorge.cano@segurex.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tracker.example.test']);
        Queue::fake();
        foreach ([self::EDWARD, self::JHON] as $email) {
            NotificationRecipient::factory()->create(['email' => $email, 'kind' => NotificationRecipient::KIND_NEW_APP, 'active' => true]);
        }
    }

    private function row(string $recipient): OutboundEmail
    {
        return OutboundEmail::query()->where('recipient', $recipient)->sole();
    }

    public function test_each_recipient_gets_a_subject_ending_with_their_own_valid_tag(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-24', 'name' => 'Gestor Cartera']);

        $edward = $this->row(self::EDWARD);
        $jhon = $this->row(self::JHON);

        $this->assertSame('Nueva aplicación APP-24 · Gestor Cartera '.ReplyToken::tag($app, self::EDWARD), $edward->subject);
        $this->assertSame('Nueva aplicación APP-24 · Gestor Cartera '.ReplyToken::tag($app, self::JHON), $jhon->subject);
        $this->assertNotSame($edward->subject, $jhon->subject);

        [$code, $token] = ReplyToken::parse($edward->subject);
        $this->assertSame('APP-24', $code);
        $this->assertTrue(ReplyToken::verify($app->id, self::EDWARD, $token));
        $this->assertFalse(ReplyToken::verify($app->id, self::JHON, $token), "Edward's tag must not authorize Jhon.");
    }

    public function test_the_body_and_headers_are_the_same_for_everyone_and_carry_no_token(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-24', 'name' => 'Gestor Cartera']);

        $edward = $this->row(self::EDWARD);
        $jhon = $this->row(self::JHON);

        $this->assertSame($edward->body_html, $jhon->body_html);
        $this->assertSame($edward->headers, $jhon->headers);
        $token = ReplyToken::parse($edward->subject)[1];
        $this->assertStringNotContainsString($token, $edward->body_html);
        $this->assertStringNotContainsString($token, json_encode($edward->headers));
    }

    public function test_the_tag_survives_the_200_character_cap_on_a_very_long_name(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-24', 'name' => str_repeat('ñ', 400)]);

        $subject = $this->row(self::EDWARD)->subject;

        $this->assertStringEndsWith(' '.ReplyToken::tag($app, self::EDWARD), $subject);
        $this->assertSame(200 + 1 + mb_strlen(ReplyToken::tag($app, self::EDWARD)), mb_strlen($subject));
        $this->assertSame(1, preg_match_all('/\[#/', $subject));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $subject);
    }

    public function test_a_name_with_line_breaks_still_gives_a_one_line_tagged_subject(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-24', 'name' => "Gestor\r\nBcc: attacker@example.test"]);

        $subject = $this->row(self::EDWARD)->subject;

        $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $subject);
        $this->assertNotNull(ReplyToken::parse($subject));
    }

    public function test_a_name_that_imitates_a_tag_cannot_replace_the_real_one(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-24', 'name' => 'Trampa [#APP-99-ffffffffffffffff]']);

        [$code, $token] = ReplyToken::parse($this->row(self::EDWARD)->subject);

        $this->assertSame('APP-24', $code);
        $this->assertTrue(ReplyToken::verify($app->id, self::EDWARD, $token));
    }

    public function test_the_email_object_keeps_a_base_subject_and_tags_it_per_address(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-24', 'name' => 'Gestor Cartera']);
        $email = NewAppEmail::build($app, null);

        $this->assertSame('Nueva aplicación APP-24 · Gestor Cartera', $email->subject);
        $this->assertSame($email->subject.' '.ReplyToken::tag($app, 'ana@example.test'), $email->subjectFor('Ana@Example.test'));
    }

    public function test_a_code_that_cannot_be_parsed_back_gets_no_tag(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-24', 'name' => 'Gestor']);
        DB::table('apps')->where('id', $app->id)->update(['code' => 'LEGACY-12345']);

        $email = NewAppEmail::build($app->fresh(), null);

        $this->assertSame($email->subject, $email->subjectFor(self::EDWARD));
    }

    public function test_a_failure_while_tagging_never_stops_the_app_from_being_created(): void
    {
        config(['app.key' => '']);

        $app = TrackedApp::factory()->create(['code' => 'APP-24', 'name' => 'Gestor Cartera']);

        $this->assertTrue($app->exists);
        $this->assertSame(2, OutboundEmail::query()->count());
        foreach (OutboundEmail::query()->get() as $row) {
            $this->assertSame('Nueva aplicación APP-24 · Gestor Cartera', $row->subject);
        }
    }

    public function test_an_invalid_recipient_is_still_skipped_without_rolling_anything_back(): void
    {
        NotificationRecipient::factory()->create(['email' => 'typo-without-at-sign', 'kind' => NotificationRecipient::KIND_NEW_APP, 'active' => true]);
        $logs = $this->captureLogs();

        $app = TrackedApp::factory()->create(['code' => 'APP-24', 'name' => 'Gestor Cartera']);

        $this->assertTrue($app->exists);
        $this->assertSame([self::EDWARD, self::JHON], OutboundEmail::query()->orderBy('recipient')->pluck('recipient')->all());
        $warnings = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'warning')));
        $this->assertCount(1, $warnings);
    }

    public function test_the_dedupe_key_and_the_after_commit_dispatch_are_unchanged(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-24', 'name' => 'Gestor Cartera']);

        $this->assertSame(['app:'.$app->id], OutboundEmail::query()->pluck('dedupe_key')->unique()->values()->all());
        Queue::assertPushed(SendOutboundEmail::class, 2);
    }

    // --- Outbox::enqueueForRecipients with a per-recipient subject -------------

    public function test_the_lenient_helper_calls_a_subject_callable_once_per_valid_recipient_with_the_normalized_address(): void
    {
        $seen = [];

        $rows = app(Outbox::class)->enqueueForRecipients(
            OutboundEmail::KIND_NEW_APP,
            'app:9',
            ['Ana@Example.test', 'not-an-address', 'bob@example.test'],
            function (string $email) use (&$seen): string {
                $seen[] = $email;

                return 'Asunto para '.$email;
            },
            '<p>x</p>',
        );

        $this->assertSame(['ana@example.test', 'bob@example.test'], $seen);
        $this->assertSame(['Asunto para ana@example.test', 'Asunto para bob@example.test'], array_map(fn (OutboundEmail $r) => $r->subject, $rows));
    }

    public function test_a_recipient_that_already_has_the_message_gets_no_duplicate_with_a_subject_callable(): void
    {
        $outbox = app(Outbox::class);
        $outbox->enqueueForRecipients('new_app', 'app:9', ['ana@example.test'], fn (string $e) => "s $e", '<p>x</p>');

        $rows = $outbox->enqueueForRecipients('new_app', 'app:9', ['ana@example.test', 'bob@example.test'], fn (string $e) => "s $e", '<p>x</p>');

        $this->assertCount(1, $rows);
        $this->assertSame('bob@example.test', $rows[0]->recipient);
        $this->assertSame(1, OutboundEmail::query()->where('recipient', 'ana@example.test')->count());
    }

    public function test_a_subject_callable_that_returns_something_else_than_a_string_is_a_programming_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(Outbox::class)->enqueueForRecipients('new_app', 'app:9', ['ana@example.test'], fn (string $e) => null, '<p>x</p>');
    }

    // --- the digest carries no tag ---------------------------------------------

    public function test_the_daily_digest_subject_has_no_reply_tag(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-06 06:00:00', 'America/Bogota'));
        $this->digestRecipients(self::EDWARD);
        $app = $this->quietApp('APP-05', 'Gestor Cartera');
        $this->audit($app->id, 'updated', ['progress' => 10], ['progress' => 20]);

        $this->assertSame(0, Artisan::call('digest:send'));

        $row = OutboundEmail::query()->where('kind', 'daily_digest')->sole();
        $this->assertSame('Resumen diario · 6 nov 2026 · 1 cambio', $row->subject);
        $this->assertNull(ReplyToken::parse($row->subject));
        $this->assertStringNotContainsString('[#', $row->subject);
    }
}
