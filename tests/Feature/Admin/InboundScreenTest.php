<?php

namespace Tests\Feature\Admin;

use App\Mail\Reply\InboxCursor;
use App\Mail\Reply\PollHeartbeat;
use App\Mail\Reply\ReplyReasons;
use App\Models\Comment;
use App\Models\InboundMessage;
use App\Models\TrackedApp;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;

/**
 * The inbound ledger page: read-only counts and the latest rows. The ledger holds no bodies.
 */
class InboundScreenTest extends AdminTestCase
{
    private function page(): string
    {
        return $this->get(route('admin.inbound.index'))->assertOk()->getContent();
    }

    private function row(string $outcome, ?string $reason, string $at, array $extra = []): InboundMessage
    {
        return InboundMessage::factory()->create(['outcome' => $outcome, 'reason' => $reason, 'received_at' => $at, ...$extra]);
    }

    public function test_it_counts_the_last_seven_days_by_outcome_and_reason(): void
    {
        $this->signInAsAdmin();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'America/Bogota'));
        $this->row('ignored', 'no_token', '2026-11-09 10:00:00');
        $this->row('ignored', 'no_token', '2026-11-08 10:00:00');
        $this->row('ignored', 'unknown_sender', '2026-11-07 10:00:00');
        $this->row('commented', null, '2026-11-06 10:00:00');
        $this->row('error', 'database', '2026-11-04 10:00:00');
        // Older than seven days: not counted.
        $this->row('ignored', 'no_token', '2026-11-02 10:00:00');

        $html = $this->page();

        $this->assertMatchesRegularExpression('/data-count="ignored:no_token">\s*2\s*</', $html);
        $this->assertMatchesRegularExpression('/data-count="ignored:unknown_sender">\s*1\s*</', $html);
        $this->assertMatchesRegularExpression('/data-count="commented:">\s*1\s*</', $html);
        $this->assertMatchesRegularExpression('/data-count="error:database">\s*1\s*</', $html);
        $this->assertMatchesRegularExpression('/data-count="total">\s*5\s*</', $html);
    }

    public function test_an_empty_ledger_says_so(): void
    {
        $this->signInAsAdmin();

        $this->get(route('admin.inbound.index'))->assertOk()->assertSee('No hay mensajes en el registro.');
    }

    public function test_the_latest_rows_are_listed_newest_first_and_capped_at_fifty_with_a_note(): void
    {
        $this->signInAsAdmin();
        InboundMessage::factory()->count(55)->create(['sender' => 'antiguo@x.test', 'received_at' => '2026-11-01 08:00:00']);
        $this->row('ignored', 'auto_reply', '2026-11-09 08:00:00', ['sender' => 'ultimo@x.test']);

        $html = $this->page();

        $this->assertSame(50, substr_count($html, 'data-inbound-row'));
        $this->assertStringContainsString('Se muestran los 50 más recientes de 56', $html);
        $this->assertLessThan(strpos($html, 'antiguo@x.test'), strpos($html, 'ultimo@x.test'));
    }

    public function test_a_row_shows_sender_masked_subject_outcome_reason_and_the_app_and_comment(): void
    {
        $this->signInAsAdmin();
        $app = TrackedApp::factory()->create(['code' => 'APP-24']);
        $comment = Comment::factory()->for($app, 'app')->create();
        $this->row('commented', null, '2026-11-06 10:30:00', [
            'sender' => 'ana@segurex.test', 'subject' => 'RE: [#APP-24-…] Gestor', 'comment_id' => $comment->id,
        ]);

        $html = $this->page();

        foreach (['ana@segurex.test', 'RE: [#APP-24-…] Gestor', '06/11/2026 10:30', 'Comentario', 'APP-24', '#'.$comment->id] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_hostile_senders_and_subjects_are_escaped(): void
    {
        $this->signInAsAdmin();
        $this->row('ignored', 'no_token', '2026-11-06 10:30:00', ['sender' => 'x"><img src=x onerror=1>@y.test', 'subject' => '<script>alert(1)</script>']);

        $html = $this->page();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_it_shows_the_poller_cursor_and_the_newest_ledger_row(): void
    {
        $this->signInAsAdmin();
        config(['graph.inbound.enabled' => true]);
        InboxCursor::put(CarbonImmutable::parse('2026-11-06 15:00:00', 'UTC'));
        $this->row('ignored', 'no_token', '2026-11-06 09:20:00');

        $html = $this->page();

        $this->assertMatchesRegularExpression('/data-config="inbound-enabled">\s*Activado/', $html);
        // The cursor is stored in UTC and shown in Bogota time.
        $this->assertStringContainsString('06/11/2026 10:00', $html);
        $this->assertStringContainsString('06/11/2026 09:20', $html);
        // The page used to say that no last-run time exists; the heartbeat replaced that text.
        $this->assertStringNotContainsString('no guarda cuándo se ejecutó', $html);
    }

    public function test_without_a_cursor_it_says_there_is_none_yet(): void
    {
        $this->signInAsAdmin();

        $this->assertStringContainsString('Todavía no hay posición guardada', $this->page());
    }

    public function test_the_page_never_selects_bodies_or_message_ids(): void
    {
        $this->signInAsAdmin();
        $this->row('ignored', 'no_token', '2026-11-06 10:30:00', ['internet_message_id' => 'identificador-privado@mail.test', 'graph_id' => 'AAMkADgraph-privado']);

        $html = $this->page();

        $this->assertStringNotContainsString('identificador-privado@mail.test', $html);
        $this->assertStringNotContainsString('AAMkADgraph-privado', $html);
    }

    public function test_the_page_never_queries_the_message_id_or_the_graph_id(): void
    {
        $this->signInAsAdmin();
        $this->row('ignored', 'no_token', '2026-11-06 10:30:00');
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->page();

        $ledger = array_filter($queries, fn (string $sql) => str_contains($sql, '"inbound_messages"'));
        $this->assertNotSame([], $ledger);
        foreach ($ledger as $sql) {
            $this->assertStringNotContainsString('internet_message_id', $sql);
            $this->assertStringNotContainsString('graph_id', $sql);
            $this->assertStringNotContainsString('select *', $sql);
        }
    }

    public function test_the_page_is_read_only(): void
    {
        $this->signInAsAdmin();
        $this->row('ignored', 'no_token', '2026-11-06 10:30:00');

        $html = $this->page();

        // The only form on the page is the sign-out one of the layout.
        $this->assertStringNotContainsString('method="POST"', (string) preg_replace('/<form[^>]*data-logout.*?<\/form>/s', '', $html));
    }

    // --- the poller heartbeat ----------------------------------------------------------------------

    private function beat(bool $ok, int $minutesAgo, int $seen = 4, ?string $error = null): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-10 15:00:00', 'UTC')->subMinutes($minutesAgo));
        PollHeartbeat::record($ok, $error, $seen);
        $this->travelTo(CarbonImmutable::parse('2026-11-10 15:00:00', 'UTC'));
    }

    public function test_it_shows_when_the_reader_last_ran_with_the_outcome_and_the_messages_seen(): void
    {
        $this->signInAsAdmin();
        config(['graph.inbound.enabled' => true]);
        $this->beat(true, 3, seen: 4);

        $html = $this->page();

        $this->assertStringContainsString('Última ejecución del lector', $html);
        $this->assertMatchesRegularExpression('/data-heartbeat="ok"/', $html);
        $this->assertStringContainsString('hace 3 minutos', $html);
        // 15:00 UTC minus 3 minutes is 09:57 in Bogota.
        $this->assertStringContainsString('10/11/2026 09:57', $html);
        $this->assertStringContainsString('Terminó bien', $html);
        $this->assertMatchesRegularExpression('/Mensajes vistos[^<]*<\/dt>\s*<dd[^>]*>\s*4\s*</', $html);
        $this->assertStringNotContainsString('data-heartbeat-warning', $html);
    }

    public function test_a_failed_run_shows_the_error_class_and_nothing_else(): void
    {
        $this->signInAsAdmin();
        config(['graph.inbound.enabled' => true]);
        $this->beat(false, 1, seen: 0, error: 'GraphTransientException');

        $html = $this->page();

        $this->assertMatchesRegularExpression('/data-heartbeat="error"/', $html);
        $this->assertStringContainsString('Terminó con error', $html);
        $this->assertStringContainsString('GraphTransientException', $html);
    }

    public function test_it_says_the_heartbeat_lives_in_the_cache_and_a_wipe_resets_it(): void
    {
        $this->signInAsAdmin();

        $html = $this->page();

        $this->assertStringContainsString('se guarda en la caché', $html);
        $this->assertStringContainsString('vaciar la caché', $html);
    }

    public function test_with_the_inbox_on_a_run_older_than_ten_minutes_raises_a_warning(): void
    {
        $this->signInAsAdmin();
        config(['graph.inbound.enabled' => true]);
        $this->beat(true, 11);

        $html = $this->page();

        $this->assertStringContainsString('data-heartbeat-warning', $html);
        $this->assertStringContainsString('hace 11 minutos', $html);
        $this->assertMatchesRegularExpression('/role="alert"[^>]*data-heartbeat-warning|data-heartbeat-warning[^>]*role="alert"/', $html);
    }

    public function test_ten_minutes_is_still_on_time_and_a_disabled_inbox_never_warns(): void
    {
        $this->signInAsAdmin();
        config(['graph.inbound.enabled' => true]);
        $this->beat(true, 10);
        $this->assertStringNotContainsString('data-heartbeat-warning', $this->page());

        config(['graph.inbound.enabled' => false]);
        $this->beat(true, 300);
        $this->assertStringNotContainsString('data-heartbeat-warning', $this->page());
    }

    public function test_with_the_inbox_on_and_no_record_it_says_there_is_none_and_warns(): void
    {
        $this->signInAsAdmin();
        config(['graph.inbound.enabled' => true]);

        $html = $this->page();

        $this->assertStringContainsString('Sin registro', $html);
        $this->assertStringContainsString('data-heartbeat-warning', $html);
    }

    public function test_with_the_inbox_off_and_no_record_it_just_says_there_is_none(): void
    {
        $this->signInAsAdmin();

        $html = $this->page();

        $this->assertStringContainsString('Sin registro', $html);
        $this->assertStringNotContainsString('data-heartbeat-warning', $html);
    }

    public function test_the_page_still_renders_when_the_cache_is_down(): void
    {
        $this->signInAsAdmin();
        config(['graph.inbound.enabled' => true]);
        $this->beat(true, 1);
        Event::listen(CacheHit::class, fn (CacheHit $event) => str_starts_with($event->key, 'mail:poll-replies:') ? throw new RuntimeException('cache down') : null);

        $html = $this->page();

        $this->assertStringContainsString('Sin registro', $html);
    }

    // --- reasons in Spanish ------------------------------------------------------------------------

    public function test_every_known_reason_is_shown_in_spanish_with_the_raw_code_as_secondary_text(): void
    {
        $this->signInAsAdmin();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'America/Bogota'));
        foreach (array_keys(ReplyReasons::LABELS) as $i => $code) {
            $this->row('ignored', $code, '2026-11-09 10:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00');
        }

        $html = $this->page();

        foreach (ReplyReasons::LABELS as $code => $label) {
            $this->assertStringContainsString(e($label), $html, "No Spanish label shown for {$code}.");
            $this->assertStringContainsString('<small class="t-code" title="Código interno">'.$code.'</small>', $html);
        }
    }

    public function test_a_graph_status_reason_is_described_and_an_unknown_code_falls_back_to_the_escaped_raw_code(): void
    {
        $this->signInAsAdmin();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'America/Bogota'));
        $this->row('error', 'graph_410', '2026-11-09 10:00:00');
        $this->row('error', '<b>NovedadX</b>', '2026-11-09 10:01:00');

        $html = $this->page();

        $this->assertStringContainsString('410', (string) ReplyReasons::label('graph_410'));
        $this->assertStringContainsString(e(ReplyReasons::label('graph_410')), $html);
        $this->assertStringContainsString('&lt;b&gt;NovedadX&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>NovedadX</b>', $html);
    }

    public function test_the_outcome_codes_are_kept_as_a_title_next_to_their_spanish_labels(): void
    {
        $this->signInAsAdmin();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'America/Bogota'));
        $this->row('commented', null, '2026-11-09 10:00:00');
        $this->row('ignored', 'no_token', '2026-11-09 10:01:00');
        $this->row('error', 'database', '2026-11-09 10:02:00');

        $html = $this->page();

        foreach (['commented' => 'Comentario creado', 'ignored' => 'Ignorado', 'error' => 'Error'] as $code => $label) {
            $this->assertStringContainsString('title="'.$code.'"', $html);
            $this->assertStringContainsString($label, $html);
        }
    }
}
