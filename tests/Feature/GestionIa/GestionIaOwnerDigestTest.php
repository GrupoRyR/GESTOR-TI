<?php

namespace Tests\Feature\GestionIa;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\GestionIaTask;
use App\Models\OutboundEmail;
use App\Models\Setting;
use App\Models\User;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use RuntimeException;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G4b `gestion-ia:owner-digest`: once a week the owner of «Mis pendientes» gets one e-mail (kind gia_owner_tasks) with
 * the count of easy (level 1) pending tasks, the total pending and a link to the screen. Never a task's title, steps,
 * why, office or id. Nothing without an owner who is still an Admin, nothing when nothing is pending, one per ISO week.
 * Invented tasks only.
 */
class GestionIaOwnerDigestTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private const APP_URL = 'https://tracker.example.test';

    /** Distinctive invented texts that must never reach the e-mail. */
    private const SECRET_TEXTS = [
        'Zorzal-titulo-inventado',
        'Paso-colibri-inventado',
        'Motivo-gaviota-inventado',
        'oficina-pelicano',
        'tarea-tucan-0042',
        'Desbloquea-condor-inventado',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Queue::fake();
        config(['app.url' => self::APP_URL]);
        // Monday 30 Nov 2026 08:00 Bogotá: ISO week 2026-W49.
        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00:00', 'America/Bogota'));
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function owner(string $email = 'duena@example.test'): User
    {
        $user = User::factory()->admin()->create(['email' => $email]);
        Setting::query()->updateOrCreate(['key' => Settings::GESTION_IA_OWNER], ['value' => (string) $user->id]);

        return $user;
    }

    private function seedTasks(): void
    {
        GestionIaTask::factory()->create([
            'external_id' => 'tarea-tucan-0042',
            'office' => 'oficina-pelicano',
            'title' => 'Zorzal-titulo-inventado',
            'level' => 1,
            'unblocks' => 'Desbloquea-condor-inventado',
            'steps' => ['Paso-colibri-inventado'],
            'why' => 'Motivo-gaviota-inventado',
        ]);
        GestionIaTask::factory()->create(['level' => 1]);
        GestionIaTask::factory()->create(['level' => 2]);
        GestionIaTask::factory()->create(['level' => 3]);
        // Done tasks never count, whoever closed them.
        GestionIaTask::factory()->done()->create(['level' => 1]);
        GestionIaTask::factory()->done(GestionIaTask::DONE_BY_TRACKER)->create(['level' => 1]);
    }

    private function digest(): int
    {
        return Artisan::call('gestion-ia:owner-digest');
    }

    private function sole(): OutboundEmail
    {
        return OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_OWNER_TASKS)->sole();
    }

    public function test_without_an_owner_nothing_is_queued(): void
    {
        User::factory()->admin()->create(['email' => 'admin@example.test']);
        $this->seedTasks();

        $this->assertSame(0, $this->digest());
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_an_owner_no_longer_admin_gets_nothing(): void
    {
        $owner = $this->owner();
        $owner->forceFill(['role' => UserRole::Gerencia->value])->save();
        $this->seedTasks();

        $this->assertSame(0, $this->digest());
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_an_owner_whose_account_is_gone_gets_nothing(): void
    {
        $this->owner()->delete();
        $this->seedTasks();

        $this->assertSame(0, $this->digest());
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_nothing_pending_sends_nothing(): void
    {
        $this->owner();
        GestionIaTask::factory()->done()->create();

        $this->assertSame(0, $this->digest());
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_the_owner_gets_the_counts_only(): void
    {
        $this->owner('Duena@Example.test');
        User::factory()->admin()->create(['email' => 'otro-admin@example.test']);
        $this->seedTasks();

        $this->assertSame(0, $this->digest());

        $mail = $this->sole();
        $this->assertSame('duena@example.test', $mail->recipient);
        $this->assertSame('owner-tasks:2026-W49', $mail->dedupe_key);
        $this->assertSame('Pendientes de la semana: 2 fáciles de 4', $mail->subject);
        $this->assertSame(OutboundEmail::KIND_GIA_OWNER_TASKS, $mail->headers['X-Tracker-Kind']);

        $text = preg_replace('/\s+/u', ' ', strip_tags($mail->body_html));
        $this->assertStringContainsString('2 tareas fáciles', $text);
        $this->assertStringContainsString('4 pendientes en total', $text);

        foreach (self::SECRET_TEXTS as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $mail->body_html, $secret);
            $this->assertStringNotContainsStringIgnoringCase($secret, $mail->subject, $secret);
            $this->assertStringNotContainsStringIgnoringCase($secret, json_encode($mail->headers), $secret);
        }
        // No task's database id either: only the two counts are numbers of the tasks.
        foreach (GestionIaTask::query()->pluck('id') as $id) {
            $this->assertStringNotContainsString('pendientes/'.$id, $mail->body_html);
        }
    }

    public function test_one_easy_task_reads_in_the_singular(): void
    {
        $this->owner();
        GestionIaTask::factory()->create(['level' => 1]);

        $this->digest();

        $this->assertSame('Pendientes de la semana: 1 fácil de 1', $this->sole()->subject);
    }

    public function test_the_link_points_to_the_screen_on_app_url(): void
    {
        $this->owner();
        $this->seedTasks();

        $this->digest();

        preg_match_all('/href="([^"]+)"/', $this->sole()->body_html, $links);
        $this->assertNotEmpty($links[1]);
        $this->assertContains(self::APP_URL.'/gestion-ia/pendientes', $links[1]);
        foreach ($links[1] as $link) {
            $this->assertStringStartsWith(self::APP_URL.'/', $link);
        }
    }

    public function test_a_second_run_in_the_same_week_adds_nothing_and_next_week_adds_one(): void
    {
        $this->owner();
        $this->seedTasks();

        $this->digest();
        $this->travelTo(CarbonImmutable::parse('2026-12-06 23:30:00', 'America/Bogota'));
        $this->digest();
        $this->assertSame(1, OutboundEmail::query()->count());

        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00', 'America/Bogota'));
        $this->digest();

        $this->assertSame(
            ['owner-tasks:2026-W49', 'owner-tasks:2026-W50'],
            OutboundEmail::query()->orderBy('id')->pluck('dedupe_key')->all(),
        );
    }

    public function test_the_week_is_bogota_time(): void
    {
        $this->owner();
        $this->seedTasks();
        // Monday 04:00 UTC is still Sunday 23:00 in Bogotá: the previous week.
        $this->travelTo(CarbonImmutable::parse('2026-12-07 04:00:00', 'UTC'));

        $this->digest();

        $this->assertSame('owner-tasks:2026-W49', $this->sole()->dedupe_key);
    }

    public function test_it_is_scheduled_weekly_on_monday_at_eight_bogota_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'gestion-ia:owner-digest'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('0 8 * * 1', $event->expression);
        $this->assertSame('America/Bogota', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertLessThanOrEqual(60, $event->expiresAt);
    }

    public function test_opening_the_link_as_the_owner_changes_nothing(): void
    {
        $owner = $this->owner();
        $this->seedTasks();
        $this->digest();
        preg_match('/href="'.preg_quote(self::APP_URL, '/').'(\/gestion-ia\/pendientes)"/', $this->sole()->body_html, $match);
        $this->assertNotEmpty($match);

        $before = GestionIaTask::query()->orderBy('id')->get()->map->getAttributes()->all();
        $audits = AuditEntry::query()->count();
        $mails = OutboundEmail::query()->count();

        $this->signIn($owner, Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']));
        $this->get($match[1])->assertOk();

        $this->assertSame($before, GestionIaTask::query()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($audits, AuditEntry::query()->count());
        $this->assertSame($mails, OutboundEmail::query()->count());
    }

    public function test_a_render_failure_queues_nothing_and_logs_the_class_only(): void
    {
        $this->owner();
        $this->seedTasks();
        View::composer('emails.gestion-ia.owner-tasks', function (): void {
            throw new RuntimeException('forced failure duena@example.test Zorzal-titulo-inventado');
        });

        $logged = [];
        Log::listen(function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.' '.json_encode($message->context);
        });

        $this->assertSame(1, $this->digest());
        $output = Artisan::output();
        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString('forced failure', $output);
        foreach ($logged as $line) {
            $this->assertStringContainsString(RuntimeException::class, $line);
            $this->assertStringNotContainsString('forced failure', $line);
            $this->assertStringNotContainsString('duena@example.test', $line);
            foreach (self::SECRET_TEXTS as $secret) {
                $this->assertStringNotContainsString($secret, $line);
            }
        }
    }
}
