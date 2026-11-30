<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendOutboundEmail;
use App\Mail\Digest\DigestSchedule;
use App\Models\AuditEntry;
use App\Models\DigestRun;
use App\Models\OutboundEmail;
use App\Models\Setting;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * The deliveries page: outbox status, effective mail configuration, the digest time, and the retry of a failed row.
 */
class DeliveryScreenTest extends AdminTestCase
{
    private function page(): string
    {
        return $this->get(route('admin.deliveries.index'))->assertOk()->getContent();
    }

    /** The number shown for a data-count hook, e.g. "pending:new_app". */
    private function shown(string $html, string $key): int
    {
        $this->assertSame(1, preg_match('/data-count="'.preg_quote($key, '/').'">\s*(\d+)\s*</', $html, $match), "Count [$key] not found.");

        return (int) $match[1];
    }

    // --- summary -----------------------------------------------------------------

    public function test_the_summary_counts_rows_per_status_and_kind_and_the_held_ones(): void
    {
        $this->signInAsAdmin();
        OutboundEmail::factory()->count(2)->create(['kind' => 'new_app']);
        OutboundEmail::factory()->create(['kind' => 'daily_digest']);
        OutboundEmail::factory()->create(['kind' => 'daily_digest', 'last_error' => 'Credenciales rechazadas', 'available_at' => now()->addHour()]);
        OutboundEmail::factory()->sending()->create(['kind' => 'new_app']);
        OutboundEmail::factory()->sent()->count(3)->create(['kind' => 'daily_digest']);
        OutboundEmail::factory()->failed()->create(['kind' => 'new_app']);

        $html = $this->page();

        $this->assertSame(2, $this->shown($html, 'pending:new_app'));
        $this->assertSame(2, $this->shown($html, 'pending:daily_digest'));
        $this->assertSame(1, $this->shown($html, 'sending:new_app'));
        $this->assertSame(3, $this->shown($html, 'sent:daily_digest'));
        $this->assertSame(1, $this->shown($html, 'failed:new_app'));
        $this->assertSame(0, $this->shown($html, 'failed:daily_digest'));
        $this->assertSame(1, $this->shown($html, 'held'));
    }

    public function test_an_empty_outbox_says_so(): void
    {
        $this->signInAsAdmin();

        $this->get(route('admin.deliveries.index'))->assertOk()->assertSee('No hay correos en la bandeja de salida.');
    }

    public function test_rows_sending_for_more_than_thirty_minutes_raise_a_warning(): void
    {
        $this->signInAsAdmin();
        $stuck = OutboundEmail::factory()->sending()->create();
        $fresh = OutboundEmail::factory()->sending()->create();
        DB::table('outbound_emails')->where('id', $stuck->id)->update(['updated_at' => now()->subHours(2)]);

        $html = $this->page();

        $this->assertStringContainsString('1 correo lleva más de 30 minutos en «enviando»', $html);
        $this->assertNotNull($fresh);
    }

    public function test_no_warning_without_stuck_rows(): void
    {
        $this->signInAsAdmin();
        OutboundEmail::factory()->sending()->create();

        $this->assertStringNotContainsString('más de 30 minutos', $this->page());
    }

    // --- the list ------------------------------------------------------------------

    public function test_the_latest_rows_are_listed_with_their_state_and_capped_at_fifty_with_a_note(): void
    {
        $this->signInAsAdmin();
        OutboundEmail::factory()->count(55)->create();

        $html = $this->page();

        $this->assertSame(50, substr_count($html, 'data-delivery-row'));
        $this->assertStringContainsString('Se muestran los 50 más recientes de 55', $html);
    }

    public function test_a_row_shows_kind_recipient_subject_status_attempts_and_times(): void
    {
        $this->signInAsAdmin();
        OutboundEmail::factory()->failed()->create([
            'kind' => 'daily_digest', 'recipient' => 'ana@segurex.test', 'subject' => 'Resumen diario · 6 nov 2026', 'attempts' => 3,
            'available_at' => '2026-11-06 07:15:00',
        ]);
        OutboundEmail::factory()->sent()->create(['sent_at' => '2026-11-06 06:01:00']);

        $html = $this->page();

        foreach (['Resumen diario', 'ana@segurex.test', 'Resumen diario · 6 nov 2026', 'Fallido', '06/11/2026 07:15', '06/11/2026 06:01', 'Enviado'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_bodies_and_headers_are_never_rendered(): void
    {
        $this->signInAsAdmin();
        OutboundEmail::factory()->create([
            'body_html' => '<p>CUERPO-SECRETO-48151623</p>',
            'headers' => ['X-Tracker-Kind' => 'daily_digest', 'X-Cabecera-Privada' => 'valor-privado-4242'],
        ]);

        $html = $this->page();

        foreach (['CUERPO-SECRETO-48151623', 'valor-privado-4242', 'X-Cabecera-Privada', 'body_html'] as $needle) {
            $this->assertStringNotContainsString($needle, $html);
        }
    }

    public function test_the_page_never_queries_the_body_or_the_headers(): void
    {
        $this->signInAsAdmin();
        OutboundEmail::factory()->count(3)->create();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->page();

        $outbox = array_filter($queries, fn (string $sql) => str_contains($sql, '"outbound_emails"'));
        $this->assertNotSame([], $outbox);
        foreach ($outbox as $sql) {
            $this->assertStringNotContainsString('body_html', $sql);
            $this->assertStringNotContainsString('"headers"', $sql);
            $this->assertStringNotContainsString('select *', $sql);
        }
    }

    public function test_the_reply_tag_of_a_subject_is_masked(): void
    {
        $this->signInAsAdmin();
        OutboundEmail::factory()->create(['subject' => 'Nueva aplicación [#APP-24-0123456789abcdef] Gestor']);

        $html = $this->page();

        $this->assertStringContainsString('[#APP-24-…]', $html);
        $this->assertStringNotContainsString('0123456789abcdef', $html);
    }

    public function test_the_reply_tag_is_masked_in_errors_too(): void
    {
        $this->signInAsAdmin();
        OutboundEmail::factory()->failed()->create(['last_error' => 'Rechazado: asunto [#APP-7-fedcba9876543210]']);

        $html = $this->page();

        $this->assertStringNotContainsString('fedcba9876543210', $html);
        $this->assertStringContainsString('[#APP-7-…]', $html);
    }

    public function test_long_errors_are_truncated(): void
    {
        $this->signInAsAdmin();
        OutboundEmail::factory()->failed()->create(['last_error' => str_repeat('x', 300)]);

        $html = $this->page();

        $this->assertStringContainsString(str_repeat('x', 100), $html);
        $this->assertStringNotContainsString(str_repeat('x', 200), $html);
    }

    public function test_hostile_subjects_errors_and_recipients_are_escaped(): void
    {
        $this->signInAsAdmin();
        OutboundEmail::factory()->failed()->create([
            'subject' => '<script>alert(1)</script>',
            'recipient' => 'x"><img src=x onerror=alert(2)>@y.test',
            'last_error' => '<b>boom</b>',
        ]);

        $html = $this->page();

        foreach (['<script>alert(1)</script>', '<img src=x', '<b>boom</b>'] as $needle) {
            $this->assertStringNotContainsString($needle, $html);
        }
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    // --- configuration ---------------------------------------------------------------

    public function test_the_configuration_panel_shows_switches_and_yes_no_but_no_secret(): void
    {
        $this->signInAsAdmin();
        config([
            'graph.enabled' => true,
            'graph.inbound.enabled' => false,
            'queue.default' => 'database',
            'graph.tenant_id' => 'tenant-guid-aaaa-1111',
            'graph.client_id' => 'client-id-bbbb-2222',
            'graph.client_secret' => 'SUPER-SECRET-VALUE-3333',
            'graph.mailbox' => 'buzon.servicio@segurex.test',
        ]);

        $html = $this->page();

        $this->assertMatchesRegularExpression('/data-config="mail-enabled">\s*Activado/', $html);
        $this->assertMatchesRegularExpression('/data-config="inbound-enabled">\s*Desactivado/', $html);
        $this->assertMatchesRegularExpression('/data-config="queue">\s*database/', $html);
        $this->assertMatchesRegularExpression('/data-config="graph-configured">\s*Sí/', $html);
        foreach (['tenant-guid-aaaa-1111', 'client-id-bbbb-2222', 'SUPER-SECRET-VALUE-3333', 'buzon.servicio@segurex.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }

    public function test_missing_credentials_show_no(): void
    {
        $this->signInAsAdmin();
        config(['graph.enabled' => false, 'graph.client_secret' => null, 'graph.tenant_id' => 'x', 'graph.client_id' => 'y', 'graph.mailbox' => 'a@b.test']);

        $html = $this->page();

        $this->assertMatchesRegularExpression('/data-config="mail-enabled">\s*Desactivado/', $html);
        $this->assertMatchesRegularExpression('/data-config="graph-configured">\s*No/', $html);
    }

    // --- the digest time -------------------------------------------------------------------

    public function test_the_digest_time_panel_shows_the_effective_time_its_source_and_the_next_run(): void
    {
        $this->signInAsAdmin();
        $this->travelTo(CarbonImmutable::parse('2026-11-06 05:00:00', 'America/Bogota'));

        $html = $this->page();

        $this->assertMatchesRegularExpression('/data-config="digest-time">\s*06:00/', $html);
        $this->assertStringContainsString('valor por defecto', $html);
        $this->assertStringContainsString('06/11/2026 06:00', $html);
        $this->assertStringContainsString('hora de Bogotá', $html);
        $this->assertStringNotContainsString('Restaurar el valor por defecto', $html.'', 'Nothing to restore while the default applies.');
    }

    public function test_after_a_change_the_panel_says_it_was_adjusted_here_and_offers_to_restore(): void
    {
        $this->signInAsAdmin();
        $this->travelTo(CarbonImmutable::parse('2026-11-06 05:00:00', 'America/Bogota'));
        Setting::query()->create(['key' => Settings::DIGEST_TIME, 'value' => '07:30']);

        $html = $this->page();

        $this->assertMatchesRegularExpression('/data-config="digest-time">\s*07:30/', $html);
        $this->assertStringContainsString('ajustado aquí', $html);
        $this->assertStringContainsString('Restaurar el valor por defecto', $html);
        $this->assertStringContainsString('06/11/2026 07:30', $html);
    }

    public function test_the_last_digest_run_is_shown(): void
    {
        $this->signInAsAdmin();
        DigestRun::factory()->create(['entries_count' => 14, 'recipients_count' => 2, 'created_at' => '2026-11-05 06:00:07']);

        $html = $this->page();

        $this->assertStringContainsString('05/11/2026 06:00', $html);
        $this->assertStringContainsString('14 cambios', $html);
    }

    public function test_an_admin_sets_the_digest_time_and_it_is_audited(): void
    {
        $admin = $this->signInAsAdmin();

        $this->put(route('admin.deliveries.digest-time.update'), ['digest_time' => '07:45'])
            ->assertRedirect(route('admin.deliveries.index').'#hora-resumen')
            ->assertSessionHas('status');

        $this->assertSame('07:45', Setting::query()->where('key', 'digest.time')->value('value'));
        $this->assertSame('07:45', DigestSchedule::effectiveTime());
        $entry = AuditEntry::query()->where('event', 'setting_changed')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertNull($entry->app_id);
    }

    public function test_an_invalid_time_is_refused_with_a_message_and_keeps_what_was_typed(): void
    {
        $this->signInAsAdmin();

        foreach (['25:00', '7:30', 'later', '', '07:30:00', '07-30'] as $value) {
            $this->put(route('admin.deliveries.digest-time.update'), ['digest_time' => $value])->assertSessionHasErrors('digest_time');
        }

        $this->assertSame(0, Setting::count());
        $this->assertSame(0, AuditEntry::count());

        $this->put(route('admin.deliveries.digest-time.update'), ['digest_time' => '99:99'])->assertRedirect();
        $html = $this->followingRedirects()->get(route('admin.deliveries.index'))->getContent();
        $this->assertStringContainsString('value="99:99"', $html);
        $this->assertStringContainsString('role="alert"', $html);
    }

    public function test_array_and_missing_input_are_refused_and_do_not_break_the_page(): void
    {
        $this->signInAsAdmin();

        $this->put(route('admin.deliveries.digest-time.update'), ['digest_time' => ['07:30']])->assertSessionHasErrors('digest_time');
        $this->put(route('admin.deliveries.digest-time.update'), [])->assertSessionHasErrors('digest_time');

        $this->followingRedirects()->get(route('admin.deliveries.index'))->assertOk();
        $this->assertSame(0, Setting::count());
    }

    public function test_only_the_time_is_written_never_another_setting(): void
    {
        $this->signInAsAdmin();

        $this->put(route('admin.deliveries.digest-time.update'), ['digest_time' => '08:00', 'key' => 'app.key', 'value' => 'x', 'app_key' => 'x']);

        $this->assertSame(['digest.time'], Setting::query()->pluck('key')->all());
    }

    public function test_the_default_can_be_restored(): void
    {
        $admin = $this->signInAsAdmin();
        Setting::query()->create(['key' => Settings::DIGEST_TIME, 'value' => '07:30']);

        $this->delete(route('admin.deliveries.digest-time.restore'))
            ->assertRedirect(route('admin.deliveries.index').'#hora-resumen')
            ->assertSessionHas('status');

        $this->assertSame(0, Setting::count());
        $this->assertSame('06:00', DigestSchedule::effectiveTime());
        $this->assertSame($admin->id, AuditEntry::query()->where('event', 'setting_changed')->sole()->user_id);
    }

    public function test_restoring_when_nothing_was_adjusted_is_not_an_error(): void
    {
        $this->signInAsAdmin();

        $this->delete(route('admin.deliveries.digest-time.restore'))->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_digest_time_writes_are_rate_limited(): void
    {
        $this->signInAsAdmin();

        for ($i = 0; $i < 30; $i++) {
            $this->delete(route('admin.deliveries.digest-time.restore'))->assertRedirect();
        }

        $this->delete(route('admin.deliveries.digest-time.restore'))->assertStatus(429);
    }

    // --- retry -------------------------------------------------------------------------------

    public function test_a_failed_row_is_reset_to_pending_queued_again_and_audited(): void
    {
        $admin = $this->signInAsAdmin();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00:00', 'America/Bogota'));
        $row = OutboundEmail::factory()->failed()->create(['attempts' => 6, 'available_at' => now()->subDay(), 'kind' => 'daily_digest']);

        $this->post(route('admin.deliveries.retry', $row->id))
            ->assertRedirect(route('admin.deliveries.index'))
            ->assertSessionHas('status');

        $row->refresh();
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertNull($row->last_error);
        $this->assertSame('2026-11-06 10:00:00', $row->available_at->format('Y-m-d H:i:s'));
        Queue::assertPushed(SendOutboundEmail::class, fn (SendOutboundEmail $job) => $job->outboundEmailId === $row->id);

        $entry = AuditEntry::query()->where('event', 'outbox_retried')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame($row->id, $entry->auditable_id);
        $this->assertNull($entry->app_id);
        $this->assertSame(['kind' => 'daily_digest', 'previous_attempts' => 6], $entry->new_values);
    }

    public function test_only_a_failed_row_can_be_retried_and_nothing_else_happens(): void
    {
        $this->signInAsAdmin();
        Queue::fake();

        foreach ([OutboundEmail::factory()->create(), OutboundEmail::factory()->sending()->create(), OutboundEmail::factory()->sent()->create()] as $row) {
            $before = $row->only(['status', 'attempts']);

            $this->post(route('admin.deliveries.retry', $row->id))
                ->assertRedirect(route('admin.deliveries.index'))
                ->assertSessionHas('admin_error');

            $this->assertSame($before, $row->fresh()->only(['status', 'attempts']));
        }

        Queue::assertNothingPushed();
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_retrying_a_row_that_no_longer_exists_is_a_friendly_error(): void
    {
        $this->signInAsAdmin();
        Queue::fake();

        $this->post(route('admin.deliveries.retry', 424242))->assertSessionHas('admin_error');

        Queue::assertNothingPushed();
    }

    public function test_the_retry_button_comes_with_the_warning_about_duplicates_and_so_does_the_confirmation(): void
    {
        $this->signInAsAdmin();
        Queue::fake();
        $row = OutboundEmail::factory()->failed()->create();
        $hint = 'Comprueba antes si la persona ya recibió el correo: reintentar puede duplicarlo';

        $this->assertStringContainsString($hint, $this->page());

        $this->post(route('admin.deliveries.retry', $row->id))->assertSessionHas('status', fn (string $message) => str_contains($message, $hint));
    }

    public function test_the_duplicate_warning_is_not_shown_when_nothing_can_be_retried(): void
    {
        $this->signInAsAdmin();
        OutboundEmail::factory()->sent()->create();

        $this->assertStringNotContainsString('puede duplicarlo', $this->page());
    }

    public function test_the_retry_button_is_offered_only_for_failed_rows(): void
    {
        $this->signInAsAdmin();
        $failed = OutboundEmail::factory()->failed()->create();
        $sent = OutboundEmail::factory()->sent()->create();

        $html = $this->page();

        $this->assertStringContainsString(route('admin.deliveries.retry', $failed->id), $html);
        $this->assertStringNotContainsString(route('admin.deliveries.retry', $sent->id), $html);
    }

    public function test_retry_does_not_touch_the_content_of_the_message(): void
    {
        $this->signInAsAdmin();
        Queue::fake();
        $row = OutboundEmail::factory()->failed()->create(['subject' => 'Asunto original', 'body_html' => '<p>cuerpo original</p>', 'recipient' => 'ana@segurex.test']);

        $this->post(route('admin.deliveries.retry', $row->id));

        $row->refresh();
        $this->assertSame(['Asunto original', '<p>cuerpo original</p>', 'ana@segurex.test'], [$row->subject, $row->body_html, $row->recipient]);
    }
}
