<?php

namespace Tests\Feature\Mail;

use App\Mail\Digest\DigestSender;
use App\Mail\Digest\DigestWindow;
use App\Models\DigestRun;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use RuntimeException;
use Tests\Feature\Concerns\WithoutAuditTriggers;
use Tests\Support\BuildsAuditFixtures;
use Tests\Support\FakesGraph;
use Tests\TestCase;

/**
 * digest:send: the id watermark, the lag, what is (not) written when there is nothing to send,
 * and the transaction that keeps the outbox rows and the watermark together.
 */
class DigestCommandTest extends TestCase
{
    use BuildsAuditFixtures;
    use FakesGraph;
    use RefreshDatabase;
    use WithoutAuditTriggers;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tracker.example.test']);
        // 06:00 in Bogota on 6 Nov 2026 (the app timezone).
        $this->travelTo(CarbonImmutable::parse('2026-11-06 06:00:00', 'America/Bogota'));
        Queue::fake();
        $this->digestRecipients('elena.ramos@segurex.com', 'jorge.cano@segurex.com');
    }

    private function send(array $options = []): int
    {
        return Artisan::call('digest:send', $options);
    }

    /**
     * Three entries of an app, an hour old: ids 1, 2, 3.
     */
    private function someEntries(): void
    {
        $app = $this->quietApp('APP-05', 'Gestor Cartera');
        $this->audit($app->id, 'updated', ['progress' => 10], ['progress' => 20]);
        $this->audit($app->id, 'updated', ['progress' => 20], ['progress' => 30]);
        $this->audit($app->id, 'updated', ['progress' => 30], ['progress' => 40]);
    }

    public function test_the_first_digest_covers_everything_and_writes_one_row_per_recipient_and_one_run(): void
    {
        $this->someEntries();

        $this->assertSame(0, $this->send());

        $rows = OutboundEmail::query()->orderBy('recipient')->get();
        $this->assertSame(['elena.ramos@segurex.com', 'jorge.cano@segurex.com'], $rows->pluck('recipient')->all());
        foreach ($rows as $row) {
            $this->assertSame('daily_digest', $row->kind);
            $this->assertSame('digest:3', $row->dedupe_key);
            $this->assertSame(['X-Tracker-Kind' => 'daily_digest'], $row->headers);
            $this->assertSame('Resumen diario · 6 nov 2026 · 3 cambios', $row->subject);
            $this->assertSame(OutboundEmail::STATUS_PENDING, $row->status);
        }
        $run = DigestRun::query()->sole();
        $this->assertSame([1, 3, 3, 2], [$run->from_audit_id, $run->to_audit_id, $run->entries_count, $run->recipients_count]);
    }

    public function test_only_rows_above_the_watermark_and_older_than_the_lag_are_taken(): void
    {
        $app = $this->quietApp('APP-05');
        foreach (range(1, 5) as $i) {
            $this->audit($app->id, 'updated', ['progress' => $i], ['progress' => $i + 1], null, $i === 5 ? now()->subSeconds(10)->toDateTimeString() : null);
        }
        DigestRun::factory()->create(['from_audit_id' => 1, 'to_audit_id' => 2]);

        $this->send();

        // Ids 3 and 4 only: 1 and 2 were in the previous digest, 5 is newer than the 60 s lag.
        $run = DigestRun::query()->orderByDesc('id')->first();
        $this->assertSame([3, 4, 2], [$run->from_audit_id, $run->to_audit_id, $run->entries_count]);
        $this->assertSame('digest:4', OutboundEmail::query()->first()->dedupe_key);
    }

    public function test_the_lag_option_changes_what_counts_as_fresh(): void
    {
        $app = $this->quietApp('APP-05');
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2], null, now()->subSeconds(30)->toDateTimeString());

        $this->send();
        $this->assertSame(0, DigestRun::query()->count(), 'A 30-second-old row is inside the default 60-second lag.');

        $this->send(['--lag' => 10]);
        $this->assertSame(1, DigestRun::query()->count());
    }

    public function test_only_fresh_rows_means_nothing_is_written(): void
    {
        $app = $this->quietApp('APP-05');
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2], null, now()->subSeconds(5)->toDateTimeString());

        $this->assertSame(0, $this->send());

        $this->assertSame(0, DigestRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_an_empty_window_writes_nothing_and_logs_one_line(): void
    {
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->send());

        $this->assertSame(0, DigestRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertCount(1, $logs->getArrayCopy());
        $this->assertStringContainsString('no new audit entries', $logs->getArrayCopy()[0]);
    }

    public function test_without_active_recipients_nothing_is_written_and_the_watermark_does_not_move(): void
    {
        DB::table('notification_recipients')->update(['active' => false]);
        $this->someEntries();
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->send());

        $this->assertSame(0, DigestRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertCount(1, $logs->getArrayCopy());
        $this->assertStringContainsString('no active daily_digest recipients', $logs->getArrayCopy()[0]);

        // A recipient added later gets everything that was waiting.
        $this->digestRecipients('new.person@segurex.com');
        $this->send();
        $this->assertSame(['new.person@segurex.com'], OutboundEmail::query()->pluck('recipient')->all());
        $this->assertSame([1, 3, 3], [DigestRun::query()->sole()->from_audit_id, DigestRun::query()->sole()->to_audit_id, DigestRun::query()->sole()->entries_count]);
    }

    public function test_recipients_of_the_other_kind_or_with_a_bad_address_do_not_count(): void
    {
        DB::table('notification_recipients')->delete();
        $this->digestRecipients('not-an-address');
        NotificationRecipient::factory()->create(['email' => 'new@segurex.com', 'kind' => 'new_app', 'active' => true]);
        $this->someEntries();

        $this->send();

        $this->assertSame(0, DigestRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_a_second_run_with_nothing_new_sends_nothing(): void
    {
        $this->someEntries();
        $this->send();
        OutboundEmail::query()->delete();

        $this->send();

        $this->assertSame(1, DigestRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_a_second_run_sends_only_the_new_entries(): void
    {
        $this->someEntries();
        $this->send();
        $app = TrackedApp::query()->where('code', 'APP-05')->firstOrFail();
        $this->audit($app->id, 'updated', ['progress' => 40], ['progress' => 55]);
        $this->audit($app->id, 'updated', ['progress' => 55], ['progress' => 70]);

        $this->send();

        $this->assertSame(2, DigestRun::query()->count());
        $second = DigestRun::query()->orderByDesc('id')->first();
        $this->assertSame([4, 5, 2, 2], [$second->from_audit_id, $second->to_audit_id, $second->entries_count, $second->recipients_count]);
        $latest = OutboundEmail::query()->where('dedupe_key', 'digest:5')->firstOrFail();
        $this->assertStringContainsString('2 cambios', $latest->subject);
        $this->assertStringContainsString('55%', $latest->body_html);
        $this->assertStringNotContainsString('20%', $latest->body_html);
    }

    public function test_a_failure_while_building_rolls_back_the_run_and_the_next_run_retries_the_same_window(): void
    {
        $this->someEntries();
        $fail = true;
        View::composer('emails.digest', function () use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('template exploded');
            }
        });
        $logs = $this->captureLogs();

        $this->assertSame(1, $this->send());

        $this->assertSame(0, DigestRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        $errors = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'error')));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('template exploded', $errors[0]);
        $this->assertStringNotContainsString('elena.ramos', $errors[0]);

        $fail = false;
        $this->assertSame(0, $this->send());

        $this->assertSame(1, DigestRun::query()->count());
        $this->assertSame([1, 3, 3], [DigestRun::query()->sole()->from_audit_id, DigestRun::query()->sole()->to_audit_id, DigestRun::query()->sole()->entries_count]);
        $this->assertSame(2, OutboundEmail::query()->count());
    }

    public function test_a_failure_while_writing_the_run_row_rolls_back_the_outbox_rows(): void
    {
        $this->someEntries();
        DigestRun::creating(fn () => throw new RuntimeException('run row failed'));

        try {
            $this->assertSame(1, $this->send());
        } finally {
            DigestRun::flushEventListeners();
        }

        $this->assertSame(0, DigestRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_in_production_an_unusable_app_url_stops_the_digest_without_moving_the_watermark(): void
    {
        $this->someEntries();
        $this->app['env'] = 'production';
        config(['app.url' => 'https://tracker.test']);
        $logs = $this->captureLogs();

        $this->assertSame(1, $this->send());

        $this->assertSame(0, DigestRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertStringContainsString('APP_URL', implode("\n", $logs->getArrayCopy()));
    }

    public function test_dry_run_prints_the_html_and_the_counts_and_writes_nothing(): void
    {
        $this->someEntries();
        Http::fake();
        Cache::spy();

        $this->assertSame(0, $this->send(['--dry-run' => true]));

        $output = Artisan::output();
        $this->assertStringContainsString('<html lang="es"', $output);
        $this->assertStringContainsString('Gestor Cartera', $output);
        $this->assertStringContainsString('audit ids 1 to 3, 3 entries, 0 new apps, 1 apps with changes, 0 comments, 0 priority changes', $output);
        $this->assertStringContainsString('Subject: Resumen diario · 6 nov 2026 · 3 cambios', $output);
        $this->assertSame(0, DigestRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('audit_log')->where('id', '>', 3)->count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        // No lock, no cache entry: a dry run must be usable while a real run is going on.
        Cache::shouldNotHaveReceived('lock');
        Cache::shouldNotHaveReceived('put');
        Cache::shouldNotHaveReceived('add');
    }

    // --- overlapping runs ---------------------------------------------------------

    public function test_a_second_run_while_one_holds_the_lock_exits_cleanly_without_side_effects(): void
    {
        $this->someEntries();
        $lock = Cache::lock('digest:send', 600);
        $this->assertTrue($lock->get());
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->send());

        $this->assertSame(0, DigestRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertStringContainsString('already running', Artisan::output());
        $this->assertCount(1, $logs->getArrayCopy());
        $this->assertStringContainsString('already running', $logs->getArrayCopy()[0]);

        $lock->release();
        $this->assertSame(0, $this->send());
        $this->assertSame(1, DigestRun::query()->count());
    }

    public function test_the_lock_is_released_after_a_run_even_when_it_fails(): void
    {
        $this->someEntries();
        DigestRun::creating(fn () => throw new RuntimeException('run row failed'));

        try {
            $this->assertSame(1, $this->send());
        } finally {
            DigestRun::flushEventListeners();
        }

        $lock = Cache::lock('digest:send', 600);
        $this->assertTrue($lock->get(), 'A failed run must not leave the lock behind.');
        $lock->release();
    }

    public function test_a_run_started_inside_another_one_is_turned_away_by_the_lock(): void
    {
        $this->someEntries();
        $inner = null;
        View::composer('emails.digest', function () use (&$inner): void {
            // Runs while the outer digest is being built, with the lock held and its transaction open.
            $inner ??= Artisan::call('digest:send');
        });

        $this->assertSame(0, $this->send());

        $this->assertSame(0, $inner);
        $this->assertSame(1, DigestRun::query()->count());
        $this->assertSame(2, OutboundEmail::query()->count());
    }

    public function test_the_loser_of_an_interleaved_pair_rolls_back_and_every_entry_is_reported_once(): void
    {
        $this->someEntries();
        $app = TrackedApp::query()->where('code', 'APP-05')->firstOrFail();
        // B resolved its window before A committed: it also saw a fourth entry.
        $this->audit($app->id, 'updated', ['progress' => 40], ['progress' => 50]);
        $loser = DigestWindow::resolve(0);
        $this->assertSame([1, 4], [$loser->first, $loser->upper]);
        // A took the window up to id 3 (the fourth entry was still inside the lag for A).
        DigestRun::factory()->create(['from_audit_id' => 1, 'to_audit_id' => 3, 'entries_count' => 3]);

        $result = app(DigestSender::class)->send($loser, ['elena.ramos@segurex.com']);

        $this->assertNull($result, 'The loser must report that its window was already taken.');
        $this->assertSame(0, OutboundEmail::query()->count(), 'Its outbox rows are rolled back with its insert.');
        $this->assertSame(1, DigestRun::query()->count());

        // The next run starts after A's watermark and reports the fourth entry, exactly once.
        $this->assertSame(0, $this->send());
        $second = DigestRun::query()->orderByDesc('id')->first();
        $this->assertSame([4, 4, 1], [$second->from_audit_id, $second->to_audit_id, $second->entries_count]);
    }

    public function test_covering_the_same_window_twice_is_a_no_op_and_never_writes_a_second_run_row(): void
    {
        $this->someEntries();
        $window = DigestWindow::resolve(0);
        $sender = app(DigestSender::class);

        $this->assertSame(1, $sender->send($window, ['elena.ramos@segurex.com']));
        $this->assertNull($sender->send($window, ['elena.ramos@segurex.com']));

        $this->assertSame(1, DigestRun::query()->count());
        $this->assertSame(1, DigestRun::query()->sole()->recipients_count);
        $this->assertSame(1, OutboundEmail::query()->count());
    }

    public function test_the_run_table_refuses_two_digests_that_start_at_the_same_audit_id(): void
    {
        DigestRun::factory()->create(['from_audit_id' => 5, 'to_audit_id' => 9]);

        $this->expectException(UniqueConstraintViolationException::class);

        DigestRun::factory()->create(['from_audit_id' => 5, 'to_audit_id' => 12]);
    }

    // --- the window cap -------------------------------------------------------------

    public function test_a_big_backlog_drains_over_successive_runs_and_says_how_much_is_left(): void
    {
        config(['digest.max_entries' => 5]);
        $app = $this->quietApp('APP-05', 'Gestor Cartera');
        foreach (range(1, 12) as $i) {
            $this->audit($app->id, 'updated', ['progress' => $i], ['progress' => $i + 1], null, '2026-11-05 10:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00');
        }

        $this->assertSame(0, $this->send());
        $first = DigestRun::query()->orderBy('id')->first();
        $this->assertSame([1, 5, 5], [$first->from_audit_id, $first->to_audit_id, $first->entries_count]);
        $body = OutboundEmail::query()->where('dedupe_key', 'digest:5')->firstOrFail()->body_html;
        $this->assertStringContainsString('Este resumen cubre los cambios hasta 05/11 10:05; quedan 7 cambios por enviar en el siguiente resumen.', $body);
        $this->assertStringContainsString('Avance: 5% → 6%', $body);
        $this->assertStringNotContainsString('Avance: 6% → 7%', $body);

        $this->assertSame(0, $this->send());
        $this->assertSame([6, 10, 5], [DigestRun::query()->orderByDesc('id')->first()->from_audit_id, DigestRun::query()->orderByDesc('id')->first()->to_audit_id, DigestRun::query()->orderByDesc('id')->first()->entries_count]);

        $this->assertSame(0, $this->send());
        $last = DigestRun::query()->orderByDesc('id')->first();
        $this->assertSame([11, 12, 2], [$last->from_audit_id, $last->to_audit_id, $last->entries_count]);
        $lastBody = OutboundEmail::query()->where('dedupe_key', 'digest:12')->firstOrFail()->body_html;
        $this->assertStringNotContainsString('quedan', $lastBody);

        $this->assertSame(3, DigestRun::query()->count());
        $this->assertSame(0, $this->send());
        $this->assertSame(3, DigestRun::query()->count(), 'Everything was reported exactly once.');
    }

    public function test_one_left_over_change_is_singular(): void
    {
        config(['digest.max_entries' => 5]);
        $app = $this->quietApp('APP-05');
        foreach (range(1, 6) as $i) {
            $this->audit($app->id, 'updated', ['progress' => $i], ['progress' => $i + 1]);
        }

        $this->send();

        $this->assertStringContainsString('queda 1 cambio por enviar en el siguiente resumen', OutboundEmail::query()->first()->body_html);
    }

    public function test_a_window_within_the_cap_has_no_notice(): void
    {
        config(['digest.max_entries' => 5]);
        $this->someEntries();

        $this->send();

        $this->assertStringNotContainsString('Este resumen cubre', OutboundEmail::query()->first()->body_html);
    }

    public function test_fresh_rows_beyond_the_cap_are_not_counted_as_a_backlog(): void
    {
        config(['digest.max_entries' => 3]);
        $this->someEntries();
        $app = TrackedApp::query()->where('code', 'APP-05')->firstOrFail();
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2], null, now()->subSeconds(5)->toDateTimeString());

        $this->send();

        $this->assertStringNotContainsString('Este resumen cubre', OutboundEmail::query()->first()->body_html);
    }

    // --- configuration ---------------------------------------------------------------------

    public function test_the_default_cap_is_2000_entries(): void
    {
        $this->assertSame(2000, config('digest.max_entries'));
    }

    // --- observability -------------------------------------------------------------------

    public function test_invalid_recipient_addresses_are_counted_in_their_own_log_line(): void
    {
        DB::table('notification_recipients')->delete();
        $this->digestRecipients('elena.ramos@segurex.com', 'not-an-address', 'also wrong');
        $this->someEntries();
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->send());

        $warnings = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'warning')));
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('2 active daily_digest recipient(s) have an invalid address', $warnings[0]);
        $this->assertStringNotContainsString('not-an-address', $warnings[0]);
        $this->assertSame(['elena.ramos@segurex.com'], OutboundEmail::query()->pluck('recipient')->all());
    }

    public function test_only_invalid_addresses_log_both_facts_separately(): void
    {
        DB::table('notification_recipients')->delete();
        $this->digestRecipients('not-an-address');
        $this->someEntries();
        $logs = $this->captureLogs();

        $this->send();

        $lines = $logs->getArrayCopy();
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('invalid address', $lines[0]);
        $this->assertStringContainsString('no active daily_digest recipients', $lines[1]);
    }

    public function test_a_failure_logs_how_many_days_the_digest_has_been_missing(): void
    {
        $this->someEntries();
        DigestRun::factory()->create(['from_audit_id' => 0, 'to_audit_id' => 0, 'created_at' => now()->subDays(3)->startOfDay()->addHours(6)]);
        $this->withoutAuditTriggers();
        DB::table('audit_log')->update(['created_at' => now()->subHour()]);
        DigestRun::creating(fn () => throw new RuntimeException('run row failed'));
        $logs = $this->captureLogs();

        try {
            $this->send();
        } finally {
            DigestRun::flushEventListeners();
        }

        $errors = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'error')));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('"days_without_digest":3', $errors[0]);
    }

    public function test_a_failure_before_any_digest_ever_ran_logs_no_day_count(): void
    {
        $this->someEntries();
        DigestRun::creating(fn () => throw new RuntimeException('run row failed'));
        $logs = $this->captureLogs();

        try {
            $this->send();
        } finally {
            DigestRun::flushEventListeners();
        }

        $errors = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'error')));
        $this->assertStringContainsString('"days_without_digest":null', $errors[0]);
    }

    public function test_dry_run_with_nothing_to_report_says_so(): void
    {
        $this->assertSame(0, $this->send(['--dry-run' => true]));

        $this->assertStringContainsString('No new audit entries', Artisan::output());
        $this->assertStringNotContainsString('<html', Artisan::output());
    }

    public function test_a_lag_that_is_not_a_whole_number_is_refused(): void
    {
        $this->someEntries();

        foreach (['abc', '-5', '1.5'] as $lag) {
            $this->assertSame(1, $this->send(['--lag' => $lag]));
        }

        $this->assertSame(0, DigestRun::query()->count());
    }
}
