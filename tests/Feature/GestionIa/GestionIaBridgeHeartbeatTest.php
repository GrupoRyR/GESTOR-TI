<?php

namespace Tests\Feature\GestionIa;

use App\Enums\UserRole;
use App\Mail\GestionIa\BridgeSilenceNotifier;
use App\Models\GestionIaToken;
use App\Models\OutboundEmail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Contract 1.5 (T2): the heartbeat. The Tracker stores when the bridge token last called `GET /bridge/changes`; a check
 * every 5 minutes e-mails the owners once per outage when 15 minutes pass without a call inside working hours (Monday to
 * Friday, 06:00 to 17:00 Bogotá in config/gestion_ia.php). Nothing before the first call; a new call re-arms it. Invented data only.
 */
class GestionIaBridgeHeartbeatTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://tracker.example.test/api/v1/gestion-ia/bridge';

    private const APP_URL = 'https://tracker.example.test';

    private string $token;

    private GestionIaToken $row;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        RateLimiter::clear('gestion-ia-failed:127.0.0.1');
        config(['gestion_ia.require_https' => true, 'app.url' => self::APP_URL]);

        // Monday 14 December 2026, 10:00 in Bogotá.
        $this->at('2026-12-14 10:00');
        [$this->token, $this->row] = GestionIaToken::issueBridge('Puente del centro');
        User::factory()->admin()->create(['email' => 'duena@example.test']);
        User::factory()->admin()->create(['email' => 'otra.admin@example.test']);
        User::factory()->create(['email' => 'lector@example.test']);
    }

    private function at(string $bogota): void
    {
        $this->travelTo(CarbonImmutable::parse($bogota, 'America/Bogota'));
    }

    private function poll(string $path = '/changes'): TestResponse
    {
        RateLimiter::clear('gestion-ia-changes:'.$this->row->id);
        RateLimiter::clear('gestion-ia-token:'.$this->row->id);

        return $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token])
            ->get(self::BASE.$path, ['HTTPS' => 'on'])->assertOk();
    }

    private function check(string $expected): void
    {
        $this->artisan('gestion-ia:bridge-heartbeat')->expectsOutputToContain('Gestión IA bridge heartbeat: '.$expected)->assertSuccessful();
    }

    private function mails(): int
    {
        return OutboundEmail::query()->count();
    }

    // ---- Arming --------------------------------------------------------------------------------------------------------

    public function test_a_changes_call_stores_its_time_at_most_once_a_minute(): void
    {
        $this->assertNull($this->row->fresh()->changes_seen_at);

        $this->poll();
        $this->assertSame(now()->getTimestamp(), $this->row->fresh()->changes_seen_at->getTimestamp());

        $this->travel(30)->seconds();
        $this->poll();
        $this->assertSame(now()->subSeconds(30)->getTimestamp(), $this->row->fresh()->changes_seen_at->getTimestamp());

        $this->travel(31)->seconds();
        $this->poll();
        $this->assertSame(now()->getTimestamp(), $this->row->fresh()->changes_seen_at->getTimestamp());
    }

    public function test_a_304_also_counts_as_a_call(): void
    {
        $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token, 'If-None-Match' => '"0"'])
            ->get(self::BASE.'/changes?after=0', ['HTTPS' => 'on'])->assertStatus(304);

        $this->assertNotNull($this->row->fresh()->changes_seen_at);
    }

    public function test_the_other_bridge_routes_do_not_arm_it(): void
    {
        $this->poll('/tasks/marks');
        $this->assertNull($this->row->fresh()->changes_seen_at);

        $this->travel(2)->hours();
        $this->check(BridgeSilenceNotifier::NOT_ARMED);
        $this->assertSame(0, $this->mails());
    }

    public function test_nothing_is_sent_before_the_first_changes_call(): void
    {
        $this->travel(3)->hours();

        $this->check(BridgeSilenceNotifier::NOT_ARMED);
        $this->assertSame(0, $this->mails());
    }

    public function test_a_revoked_token_does_not_count(): void
    {
        $this->poll();
        $this->row->fresh()->revoke();
        $this->travel(30)->minutes();

        $this->check(BridgeSilenceNotifier::NOT_ARMED);
        $this->assertSame(0, $this->mails());
    }

    // ---- One e-mail per outage -----------------------------------------------------------------------------------------

    public function test_15_silent_minutes_in_working_hours_send_one_e_mail_to_each_owner(): void
    {
        $this->poll();

        $this->travel(14)->minutes();
        $this->check(BridgeSilenceNotifier::CALLING);
        $this->assertSame(0, $this->mails());

        $this->travel(1)->minutes();
        $this->check(BridgeSilenceNotifier::QUEUED);

        $mails = OutboundEmail::query()->orderBy('recipient')->get();
        $this->assertSame(['duena@example.test', 'otra.admin@example.test'], $mails->pluck('recipient')->all());
        $this->assertSame([OutboundEmail::KIND_GIA_BRIDGE_SILENT], $mails->pluck('kind')->unique()->values()->all());
        $this->assertSame('Gestión IA: el centro dejó de consultar Gestión TI', $mails->first()->subject);
        $this->assertStringContainsString('14/12/2026 10:00', $mails->first()->body_html);
        $this->assertNotNull($this->row->fresh()->silence_alerted_at);
    }

    public function test_the_same_outage_sends_nothing_more(): void
    {
        $this->poll();
        $this->travel(15)->minutes();
        $this->check(BridgeSilenceNotifier::QUEUED);

        foreach ([5, 60, 240] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->check(BridgeSilenceNotifier::ALREADY_SENT);
        }

        $this->assertSame(2, $this->mails());
    }

    public function test_a_new_call_re_arms_it_for_the_next_outage(): void
    {
        $this->poll();
        $this->travel(20)->minutes();
        $this->check(BridgeSilenceNotifier::QUEUED);

        $this->travel(10)->minutes();
        $this->poll();
        $this->check(BridgeSilenceNotifier::CALLING);

        $this->travel(16)->minutes();
        $this->check(BridgeSilenceNotifier::QUEUED);

        $this->assertSame(4, $this->mails());
        $this->assertSame(2, OutboundEmail::query()->distinct()->count('dedupe_key'));
    }

    // ---- Working hours -------------------------------------------------------------------------------------------------

    public function test_nothing_is_sent_out_of_hours(): void
    {
        $this->at('2026-12-14 16:40');
        $this->poll();

        $this->at('2026-12-14 17:30');
        $this->check(BridgeSilenceNotifier::OUT_OF_HOURS);
        $this->at('2026-12-15 05:59');
        $this->check(BridgeSilenceNotifier::OUT_OF_HOURS);
        $this->at('2026-12-19 11:00');
        $this->check(BridgeSilenceNotifier::OUT_OF_HOURS);

        $this->assertSame(0, $this->mails());
    }

    public function test_the_default_window_is_monday_to_friday_06_00_to_17_00(): void
    {
        $this->at('2026-12-15 05:00');
        $this->poll();

        // Before 06:00 silence does not count, however long it is.
        $this->at('2026-12-15 05:59');
        $this->check(BridgeSilenceNotifier::OUT_OF_HOURS);

        // From 06:00 it counts from the start of the window, not from the last call.
        $this->at('2026-12-15 06:14');
        $this->check(BridgeSilenceNotifier::CALLING);
        $this->at('2026-12-15 06:15');
        $this->check(BridgeSilenceNotifier::QUEUED);
        $this->assertSame(2, $this->mails());

        // 16:59 is still inside; 17:00 is the excluded end.
        $this->at('2026-12-16 16:00');
        $this->poll();
        $this->at('2026-12-16 16:59');
        $this->check(BridgeSilenceNotifier::QUEUED);
        $this->at('2026-12-16 17:00');
        $this->check(BridgeSilenceNotifier::OUT_OF_HOURS);
    }

    public function test_only_silence_inside_working_hours_counts(): void
    {
        // Friday evening the PC goes off; Monday it is still off.
        $this->at('2026-12-18 16:50');
        $this->poll();

        $this->at('2026-12-21 06:10');
        $this->check(BridgeSilenceNotifier::CALLING);
        $this->assertSame(0, $this->mails());

        $this->at('2026-12-21 06:15');
        $this->check(BridgeSilenceNotifier::QUEUED);
        $this->assertStringContainsString('18/12/2026 16:50', OutboundEmail::query()->firstOrFail()->body_html);
    }

    public function test_the_window_and_threshold_come_from_the_config(): void
    {
        config(['gestion_ia.bridge_heartbeat' => [
            'silent_minutes' => 5,
            'timezone' => 'America/Bogota',
            'days' => [6],
            'from' => '09:00',
            'until' => '12:00',
        ]]);

        $this->at('2026-12-19 09:30');
        $this->poll();
        $this->travel(5)->minutes();
        $this->check(BridgeSilenceNotifier::QUEUED);

        $this->at('2026-12-21 10:00');
        $this->check(BridgeSilenceNotifier::OUT_OF_HOURS);
    }

    public function test_an_unusable_config_falls_back_to_the_defaults(): void
    {
        config(['gestion_ia.bridge_heartbeat' => [
            'silent_minutes' => 'pronto',
            'timezone' => 'Marte/Base',
            'days' => ['lunes'],
            'from' => '25:00',
            'until' => '07:00',
        ]]);

        $this->poll();
        $this->travel(14)->minutes();
        $this->check(BridgeSilenceNotifier::CALLING);
        $this->travel(1)->minutes();
        $this->check(BridgeSilenceNotifier::QUEUED);

        $this->at('2026-12-19 11:00');
        $this->check(BridgeSilenceNotifier::OUT_OF_HOURS);
    }

    public function test_without_config_the_defaults_apply(): void
    {
        config(['gestion_ia.bridge_heartbeat' => null]);

        $this->poll();
        $this->travel(15)->minutes();
        $this->check(BridgeSilenceNotifier::QUEUED);
    }

    // ---- Recipients and content ----------------------------------------------------------------------------------------

    public function test_without_an_owner_nothing_is_sent_and_it_is_tried_again(): void
    {
        User::query()->where('role', UserRole::Admin->value)->delete();
        $this->poll();
        $this->travel(15)->minutes();

        $this->check(BridgeSilenceNotifier::NO_OWNER);
        $this->assertNull($this->row->fresh()->silence_alerted_at);

        User::factory()->admin()->create(['email' => 'nueva.admin@example.test']);
        $this->travel(5)->minutes();
        $this->check(BridgeSilenceNotifier::QUEUED);
        $this->assertSame(['nueva.admin@example.test'], OutboundEmail::query()->pluck('recipient')->all());
    }

    public function test_the_e_mail_says_only_when_the_hub_stopped_calling(): void
    {
        $this->poll();
        $this->travel(15)->minutes();
        $this->check(BridgeSilenceNotifier::QUEUED);

        $mail = OutboundEmail::query()->firstOrFail();
        $this->assertStringContainsString('dejó de consultar', $mail->body_html);
        foreach (['Puente del centro', 'trk_gia_', $this->token, 'lector@example.test', 'otra.admin@example.test'] as $private) {
            $this->assertStringNotContainsString($private, $mail->body_html.$mail->subject.json_encode($mail->headers));
        }
    }

    public function test_the_e_mail_has_its_own_kind_and_is_never_an_escalation(): void
    {
        $this->poll();
        $this->travel(15)->minutes();
        $this->check(BridgeSilenceNotifier::QUEUED);

        $this->assertSame('gia_bridge_silent', OutboundEmail::KIND_GIA_BRIDGE_SILENT);
        $this->assertContains(OutboundEmail::KIND_GIA_BRIDGE_SILENT, OutboundEmail::KINDS);
        $this->assertLessThanOrEqual(32, strlen(OutboundEmail::KIND_GIA_BRIDGE_SILENT), 'outbound_emails.kind is a string(32).');

        // Whatever counts or lists the 48 h escalations by kind sees none of these.
        $this->assertSame(0, OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_ESCALATION)->count());
        $this->assertSame(2, OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_BRIDGE_SILENT)->count());
        foreach (OutboundEmail::query()->get() as $mail) {
            $this->assertSame(['X-Tracker-Kind' => OutboundEmail::KIND_GIA_BRIDGE_SILENT], $mail->headers);
            $this->assertStringStartsWith('bridge-silent:', $mail->dedupe_key);
        }
    }

    // ---- Schedule ------------------------------------------------------------------------------------------------------

    public function test_the_check_and_the_pruning_are_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())->mapWithKeys(fn ($event) => [
            trim((string) preg_replace('/^.*artisan["\']?\s+/', '', (string) $event->command)) => $event->expression,
        ]);

        $this->assertSame('*/5 * * * *', $events['gestion-ia:bridge-heartbeat'] ?? null);
        $this->assertSame('30 3 * * *', $events['gestion-ia:bridge-events-prune'] ?? null);
    }
}
