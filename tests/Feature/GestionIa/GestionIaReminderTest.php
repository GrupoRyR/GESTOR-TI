<?php

namespace Tests\Feature\GestionIa;

use App\Models\AppRequest;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\OutboundEmail;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\GestionIa\PanelViewer;
use App\Support\GestionIa\VerifyCheck;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G4 U3: `gestion-ia:remind` reminds a check still pending 24 h after its receipt (or its last reset) to its role once (kind gia_reminder;
 * a requester's check to that requester only) and escalates it to the owner at 48 h (kind gia_escalation). Idempotent:
 * any further run sends nothing. Time is frozen at the edges. Invented data only.
 */
class GestionIaReminderTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private const APP_URL = 'https://tracker.example.test';

    private CarbonImmutable $deployedAt;

    private Company $segurex;

    private TrackedApp $cartera;

    private ProjectRole $gerente;

    private ProjectRole $analista;

    private Deployment $delivery;

    /** @var array<string, DeploymentCheck> */
    private array $checks = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Queue::fake();
        config(['app.url' => self::APP_URL]);

        $this->deployedAt = CarbonImmutable::parse('2026-11-27 08:00:00', 'America/Bogota');
        $this->travelTo($this->deployedAt);

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);

        User::factory()->admin()->create(['name' => 'Admin Uno', 'email' => 'admin1@example.test']);
        User::factory()->admin()->create(['name' => 'Admin Dos', 'email' => 'admin2@example.test']);
        User::factory()->gerencia()->create(['name' => 'Gerencia Uno', 'email' => 'gerencia@example.test']);

        $this->gerente = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'gerente-cartera', 'name' => 'Gerente de cartera']);
        $this->analista = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'analista-cartera', 'name' => 'Analista de cartera']);
        $laura = ProjectRoleMember::factory()->for($this->gerente, 'role')->create(['name' => 'Laura Méndez', 'email' => 'laura@example.test']);
        ProjectRoleMember::factory()->for($this->gerente, 'role')->create(['name' => 'Andrés Pineda', 'email' => 'andres@example.test']);
        ProjectRoleMember::factory()->for($this->analista, 'role')->create(['name' => 'Pedro Ríos', 'email' => 'pedro@example.test']);

        $this->delivery = $this->deployment('b1c2b2e');
        $request = AppRequest::factory()->for($this->cartera, 'app')->create([
            'status' => AppRequest::STATUS_DEPLOYED,
            'requester_member_id' => $laura->id,
            'requester_role_id' => $this->gerente->id,
            'requester_tenant_id' => $this->segurex->tenant_id,
            'requester_object_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
        ]);

        $this->checks = [
            'total' => $this->check($this->delivery, $this->gerente, 1, 'Abre el informe del mes y revisa el total.'),
            'passed' => $this->check($this->delivery, $this->gerente, 2, 'Filtra por asesor.', DeploymentCheck::STATUS_PASSED),
            'nit' => $this->check($this->delivery, $this->analista, 3, 'Busca un cliente por NIT.'),
            'failed' => $this->check($this->delivery, $this->gerente, 4, 'Exporta a Excel.', DeploymentCheck::STATUS_FAILED),
            'request' => $this->check($this->delivery, $this->gerente, 5, 'Prueba tu solicitud de descuentos.', DeploymentCheck::STATUS_PENDING, $request->id),
        ];
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function deployment(string $version, array $extra = []): Deployment
    {
        return Deployment::factory()->for($this->cartera, 'app')->create($extra + ['version' => $version, 'deployed_at' => $this->deployedAt]);
    }

    private function check(Deployment $deployment, ProjectRole $role, int $position, string $text, string $status = DeploymentCheck::STATUS_PENDING, ?int $requestId = null): DeploymentCheck
    {
        return DeploymentCheck::factory()->create([
            'deployment_id' => $deployment->id,
            'project_role_id' => $role->id,
            'role_key' => $role->key,
            'app_request_id' => $requestId,
            'position' => $position,
            'text' => $text,
            'status' => $status,
        ]);
    }

    private function at(string $offset): void
    {
        $this->travelTo($this->deployedAt->modify($offset));
    }

    private function remind(int $expected = 0): string
    {
        $this->assertSame($expected, Artisan::call('gestion-ia:remind'));

        return Artisan::output();
    }

    /** @return list<string> */
    private function recipients(string $kind): array
    {
        return OutboundEmail::query()->where('kind', $kind)->orderBy('recipient')->pluck('recipient')->all();
    }

    private function body(string $kind, string $recipient): string
    {
        return OutboundEmail::query()->where('kind', $kind)->where('recipient', $recipient)->sole()->body_html;
    }

    public function test_one_second_before_24_hours_nothing_is_sent(): void
    {
        $this->at('+23 hours 59 minutes 59 seconds');

        $this->remind();

        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertSame(0, DeploymentCheck::query()->whereNotNull('reminded_at')->count());
    }

    public function test_at_24_hours_each_person_is_reminded_once_of_their_own_late_checks(): void
    {
        $this->at('+24 hours');

        $output = $this->remind();

        $this->assertSame(['andres@example.test', 'laura@example.test', 'pedro@example.test'], $this->recipients(OutboundEmail::KIND_GIA_REMINDER));
        $this->assertSame([], $this->recipients(OutboundEmail::KIND_GIA_ESCALATION));

        foreach (OutboundEmail::query()->get() as $row) {
            $this->assertSame('remind:'.$this->delivery->id.':0', $row->dedupe_key);
            $this->assertSame('Pruebas por verificar en Gestor de Cartera · b1c2b2e', $row->subject);
            $this->assertSame(['X-Tracker-Kind' => 'gia_reminder', 'X-Tracker-App' => 'APP-61'], $row->headers);
            $this->assertStringContainsString('href="'.self::APP_URL.'/gestion-ia/panel/APP-61"', $row->body_html);
            $this->assertStringNotContainsString('Filtra por asesor.', $row->body_html);
            $this->assertStringNotContainsString('Exporta a Excel.', $row->body_html);
            $this->assertStringNotContainsString('lista de notificaciones', $row->body_html);
            foreach (['Laura Méndez', 'Andrés Pineda', 'Pedro Ríos', 'Admin Uno', 'laura@example.test', 'andres@example.test', 'pedro@example.test'] as $person) {
                $this->assertStringNotContainsString(e($person), $row->body_html, $person);
            }
        }

        // The requester's check reaches the requester only, never the rest of the role.
        $laura = $this->body(OutboundEmail::KIND_GIA_REMINDER, 'laura@example.test');
        $this->assertStringContainsString('Abre el informe del mes y revisa el total.', $laura);
        $this->assertStringContainsString('Prueba tu solicitud de descuentos.', $laura);
        $this->assertStringNotContainsString('Busca un cliente por NIT.', $laura);

        $andres = $this->body(OutboundEmail::KIND_GIA_REMINDER, 'andres@example.test');
        $this->assertStringContainsString('Abre el informe del mes y revisa el total.', $andres);
        $this->assertStringNotContainsString('Prueba tu solicitud de descuentos.', $andres);

        $pedro = $this->body(OutboundEmail::KIND_GIA_REMINDER, 'pedro@example.test');
        $this->assertStringContainsString('Busca un cliente por NIT.', $pedro);
        $this->assertStringNotContainsString('Abre el informe del mes', $pedro);

        foreach (['total', 'nit', 'request'] as $name) {
            $check = $this->checks[$name]->fresh();
            $this->assertEquals(now(), $check->reminded_at, $name);
            $this->assertNull($check->escalated_at, $name);
        }
        $this->assertNull($this->checks['passed']->fresh()->reminded_at);
        $this->assertNull($this->checks['failed']->fresh()->reminded_at);

        $this->assertStringContainsString('3 reminder e-mail(s) for 3 check(s), 0 escalation e-mail(s) for 0 check(s)', $output);
        $this->assertStringNotContainsString('@', $output);
    }

    public function test_a_second_run_sends_nothing_more(): void
    {
        $this->at('+24 hours');
        $this->remind();
        $first = DeploymentCheck::query()->orderBy('id')->pluck('reminded_at')->all();

        $this->at('+25 hours');
        $output = $this->remind();
        $this->remind();

        $this->assertSame(3, OutboundEmail::query()->count());
        $this->assertEquals($first, DeploymentCheck::query()->orderBy('id')->pluck('reminded_at')->all());
        $this->assertStringContainsString('0 reminder e-mail(s) for 0 check(s), 0 escalation e-mail(s) for 0 check(s)', $output);
    }

    public function test_one_second_before_48_hours_there_is_no_escalation(): void
    {
        $this->at('+24 hours');
        $this->remind();

        $this->at('+47 hours 59 minutes 59 seconds');
        $this->remind();

        $this->assertSame([], $this->recipients(OutboundEmail::KIND_GIA_ESCALATION));
        $this->assertSame(0, DeploymentCheck::query()->whereNotNull('escalated_at')->count());
    }

    public function test_at_48_hours_the_owner_gets_one_escalation_listing_the_late_checks(): void
    {
        $this->at('+24 hours');
        $this->remind();

        $this->at('+48 hours');
        $output = $this->remind();

        $this->assertSame(['admin1@example.test', 'admin2@example.test'], $this->recipients(OutboundEmail::KIND_GIA_ESCALATION));
        $this->assertSame(3, OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_REMINDER)->count());

        foreach (OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_ESCALATION)->get() as $row) {
            $this->assertSame('escalate:'.$this->delivery->id.':0', $row->dedupe_key);
            $this->assertSame('Pruebas sin verificar en Gestor de Cartera · b1c2b2e', $row->subject);
            $this->assertSame(['X-Tracker-Kind' => 'gia_escalation', 'X-Tracker-App' => 'APP-61'], $row->headers);
            $this->assertStringContainsString('href="'.self::APP_URL.'/gestion-ia/entregas/'.$this->delivery->id.'"', $row->body_html);
            foreach (['Abre el informe del mes y revisa el total.', 'Busca un cliente por NIT.', 'Prueba tu solicitud de descuentos.', 'Gerente de cartera', 'Analista de cartera', '48 h'] as $text) {
                $this->assertStringContainsString(e($text), $row->body_html, $text);
            }
            $this->assertStringNotContainsString('Filtra por asesor.', $row->body_html);
            foreach (['Laura Méndez', 'laura@example.test', 'andres@example.test', 'pedro@example.test'] as $person) {
                $this->assertStringNotContainsString(e($person), $row->body_html, $person);
            }
        }

        foreach (['total', 'nit', 'request'] as $name) {
            $this->assertEquals(now(), $this->checks[$name]->fresh()->escalated_at, $name);
        }
        $this->assertStringContainsString('0 reminder e-mail(s) for 0 check(s), 2 escalation e-mail(s) for 3 check(s)', $output);

        $this->at('+60 hours');
        $this->remind();
        $this->assertSame(5, OutboundEmail::query()->count());
    }

    public function test_a_check_never_reminded_before_48_hours_gets_the_reminder_first_then_the_escalation(): void
    {
        $this->at('+48 hours');

        $this->remind();

        $rows = OutboundEmail::query()->orderBy('id')->pluck('kind')->all();
        $this->assertSame([
            OutboundEmail::KIND_GIA_REMINDER, OutboundEmail::KIND_GIA_REMINDER, OutboundEmail::KIND_GIA_REMINDER,
            OutboundEmail::KIND_GIA_ESCALATION, OutboundEmail::KIND_GIA_ESCALATION,
        ], $rows);
        $this->assertSame(3, DeploymentCheck::query()->whereNotNull('reminded_at')->whereNotNull('escalated_at')->count());
    }

    public function test_closed_and_rolled_back_deliveries_are_ignored(): void
    {
        $this->delivery->forceFill(['status' => Deployment::STATUS_CLOSED, 'closed_at' => now()])->save();
        $rolledBack = $this->deployment('c3d4e5f', ['result' => Deployment::RESULT_ROLLED_BACK, 'status' => Deployment::STATUS_OPEN]);
        $this->check($rolledBack, $this->gerente, 1, 'Nada que verificar.');

        $this->at('+72 hours');
        $this->remind();

        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertSame(0, DeploymentCheck::query()->whereNotNull('reminded_at')->count());
        $this->assertSame(0, DeploymentCheck::query()->whereNotNull('escalated_at')->count());
    }

    public function test_a_rollback_enqueues_nothing_and_leaves_reminded_at_empty(): void
    {
        DeploymentCheck::updating(function (): void {
            if (OutboundEmail::query()->exists()) {
                throw new RuntimeException('forced failure after the enqueue');
            }
        });
        $this->at('+24 hours');

        $output = $this->remind(1);

        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertSame(0, DeploymentCheck::query()->whereNotNull('reminded_at')->count());
        $this->assertStringContainsString('1 delivery(ies) failed', $output);
        $this->assertStringNotContainsString('forced failure', $output);
    }

    public function test_record_texts_are_escaped(): void
    {
        $evil = '<script>alert(1)</script><a href="https://evil.example.test">x</a>';
        $this->checks['total']->forceFill(['text' => 'K '.$evil])->save();
        $this->cartera->forceFill(['name' => 'App '.$evil])->save();

        $this->at('+48 hours');
        $this->remind();

        $this->assertSame(5, OutboundEmail::query()->count());
        foreach (OutboundEmail::query()->get() as $row) {
            $this->assertStringNotContainsString('<script', $row->body_html);
            $this->assertStringNotContainsString('href="https://evil', $row->body_html);
            $this->assertStringContainsString('&lt;script&gt;', $row->body_html);
        }
    }

    public function test_a_get_on_each_e_mailed_link_changes_nothing(): void
    {
        $this->at('+48 hours');
        $this->remind();
        preg_match_all('/<a [^>]*href="([^"]+)"/', $this->body(OutboundEmail::KIND_GIA_REMINDER, 'laura@example.test'), $reminder);
        preg_match_all('/<a [^>]*href="([^"]+)"/', $this->body(OutboundEmail::KIND_GIA_ESCALATION, 'admin1@example.test'), $escalation);
        $reminder = array_values(array_unique($reminder[1]));
        $escalation = array_values(array_unique($escalation[1]));
        $this->assertCount(1, $reminder);
        $this->assertCount(1, $escalation);

        $admin = User::query()->where('email', 'admin1@example.test')->sole();
        $this->signIn($admin, $this->segurex);
        $before = $this->snapshot();
        $this->get($escalation[0])->assertOk();

        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => 'laura@example.test',
            'name' => 'Laura Méndez',
            'tenant_id' => $this->segurex->tenant_id,
            'object_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
            'started_at' => now()->getTimestamp(),
        ]]);
        $this->get($reminder[0])->assertOk()->assertSee('Abre el informe del mes y revisa el total.');

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_it_is_scheduled_hourly_in_bogota_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'gestion-ia:remind'));

        $this->assertCount(1, $events, 'gestion-ia:remind must be scheduled exactly once.');
        $event = $events->first();
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertSame('America/Bogota', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertLessThanOrEqual(60, $event->expiresAt);
    }

    public function test_a_check_reset_after_its_reminder_is_reminded_again_24_hours_after_the_reset(): void
    {
        $this->at('+24 hours');
        $this->remind();
        $this->assertSame(3, OutboundEmail::query()->count());

        $this->at('+30 hours');
        $this->verifyAndReset($this->checks['nit']);
        $nit = $this->checks['nit']->fresh();
        $this->assertNull($nit->reminded_at);
        $this->assertNull($nit->escalated_at);

        // The delivery is 31 h old, but the check is pending again only since its reset.
        $this->at('+31 hours');
        $this->remind();
        $this->assertSame(3, OutboundEmail::query()->count());
        $this->assertNull($this->checks['nit']->fresh()->reminded_at);

        $this->at('+54 hours');
        $output = $this->remind();
        $this->remind();

        $rows = OutboundEmail::query()->where('recipient', 'pedro@example.test')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertNotSame($rows[0]->dedupe_key, $rows[1]->dedupe_key);
        $this->assertLessThanOrEqual(120, strlen($rows[1]->dedupe_key));
        $this->assertStringContainsString('Busca un cliente por NIT.', $rows[1]->body_html);
        $this->assertEquals(now(), $this->checks['nit']->fresh()->reminded_at);
        $this->assertNull($this->checks['nit']->fresh()->escalated_at);
        $this->assertStringContainsString('1 reminder e-mail(s) for 1 check(s)', $output);

        // The other two checks, late since the receipt, are escalated; the reset one is not.
        $escalations = OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_ESCALATION)->get();
        $this->assertCount(2, $escalations);
        foreach ($escalations as $row) {
            $this->assertStringNotContainsString('Busca un cliente por NIT.', $row->body_html);
        }
    }

    public function test_a_check_reset_after_its_escalation_is_escalated_again_48_hours_after_the_reset(): void
    {
        $this->at('+48 hours');
        $this->remind();
        $this->assertSame(2, OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_ESCALATION)->count());

        $this->at('+50 hours');
        $this->verifyAndReset($this->checks['nit']);

        $this->at('+51 hours');
        $this->remind();
        $this->assertSame(5, OutboundEmail::query()->count());

        $this->at('+74 hours');
        $this->remind();
        $this->assertSame(4, OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_REMINDER)->count());
        $this->assertSame(2, OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_ESCALATION)->count());

        $this->at('+98 hours');
        $output = $this->remind();
        $this->remind();

        $escalations = OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_ESCALATION)->orderBy('id')->get();
        $this->assertCount(4, $escalations);
        $this->assertSame(2, $escalations->pluck('dedupe_key')->unique()->count());
        $this->assertStringContainsString('Busca un cliente por NIT.', $escalations[3]->body_html);
        $this->assertStringNotContainsString('Abre el informe del mes', $escalations[3]->body_html);
        $this->assertStringContainsString('48 h', $escalations[3]->body_html);
        $this->assertStringNotContainsString('98 h', $escalations[3]->body_html);
        $this->assertStringContainsString('0 reminder e-mail(s) for 0 check(s), 2 escalation e-mail(s) for 1 check(s)', $output);
    }

    public function test_a_check_reset_on_a_72_hour_old_delivery_is_late_from_its_reset(): void
    {
        $this->at('+48 hours');
        $this->remind();
        $this->assertSame(5, OutboundEmail::query()->count());

        $this->at('+72 hours');
        $this->verifyAndReset($this->checks['nit']);

        $this->at('+73 hours');
        $this->remind();
        $this->assertSame(5, OutboundEmail::query()->count());
        $this->assertNull($this->checks['nit']->fresh()->reminded_at);
        $this->assertNull($this->checks['nit']->fresh()->escalated_at);

        $this->at('+95 hours 59 minutes 59 seconds');
        $this->remind();
        $this->assertSame(5, OutboundEmail::query()->count());

        $this->at('+96 hours');
        $output = $this->remind();
        $this->assertSame(6, OutboundEmail::query()->count());
        $this->assertSame(2, OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_REMINDER)->where('recipient', 'pedro@example.test')->count());
        $this->assertNull($this->checks['nit']->fresh()->escalated_at);
        $this->assertStringContainsString('1 reminder e-mail(s) for 1 check(s), 0 escalation e-mail(s) for 0 check(s)', $output);

        $this->at('+119 hours 59 minutes 59 seconds');
        $this->remind();
        $this->assertSame(2, OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_ESCALATION)->count());

        $this->at('+120 hours');
        $output = $this->remind();
        $escalations = OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_ESCALATION)->orderBy('id')->get();
        $this->assertCount(4, $escalations);
        $this->assertStringContainsString('Busca un cliente por NIT.', $escalations[3]->body_html);
        $this->assertStringContainsString('48 h', $escalations[3]->body_html);
        $this->assertStringNotContainsString('120 h', $escalations[3]->body_html);
        $this->assertEquals(now(), $this->checks['nit']->fresh()->escalated_at);
        $this->assertStringContainsString('0 reminder e-mail(s) for 0 check(s), 2 escalation e-mail(s) for 1 check(s)', $output);
    }

    public function test_a_backdated_delivery_is_late_from_its_receipt(): void
    {
        $backdated = $this->deployment('d4e5f6a', ['deployed_at' => $this->deployedAt->subDays(5)]);
        $this->delivery->forceFill(['status' => Deployment::STATUS_CLOSED, 'closed_at' => now()])->save();
        $check = $this->check($backdated, $this->analista, 1, 'Revisa el saldo.');

        $this->at('+23 hours 59 minutes 59 seconds');
        $this->remind();
        $this->assertSame(0, OutboundEmail::query()->count());

        $this->at('+24 hours');
        $this->remind();
        $this->assertSame(['pedro@example.test'], $this->recipients(OutboundEmail::KIND_GIA_REMINDER));
        $this->assertSame([], $this->recipients(OutboundEmail::KIND_GIA_ESCALATION));
        $this->assertNull($check->fresh()->escalated_at);

        $this->at('+48 hours');
        $this->remind();
        $escalation = OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_ESCALATION)->firstOrFail();
        $this->assertStringContainsString('48 h', $escalation->body_html);
        $this->assertStringNotContainsString('168 h', $escalation->body_html);
    }

    public function test_a_future_dated_delivery_is_late_from_its_receipt(): void
    {
        $future = $this->deployment('e5f6a7b', ['deployed_at' => CarbonImmutable::parse('2037-01-01 00:00:00', 'America/Bogota')]);
        $this->delivery->forceFill(['status' => Deployment::STATUS_CLOSED, 'closed_at' => now()])->save();
        $this->check($future, $this->analista, 1, 'Revisa el saldo.');

        $this->at('+23 hours 59 minutes 59 seconds');
        $this->remind();
        $this->assertSame(0, OutboundEmail::query()->count());

        $this->at('+24 hours');
        $this->remind();
        $this->assertSame(['pedro@example.test'], $this->recipients(OutboundEmail::KIND_GIA_REMINDER));

        $this->at('+48 hours');
        $this->remind();
        $this->assertSame(['admin1@example.test', 'admin2@example.test'], $this->recipients(OutboundEmail::KIND_GIA_ESCALATION));
    }

    private function verifyAndReset(DeploymentCheck $check): void
    {
        $check->forceFill(['status' => DeploymentCheck::STATUS_PASSED, 'verified_at' => now()])->save();
        $admin = User::query()->where('email', 'admin1@example.test')->sole();
        app(VerifyCheck::class)->reset($admin, $check->deployment_id, $check->id);
        $this->assertSame(DeploymentCheck::STATUS_PENDING, $check->fresh()->status);
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'deployments' => Deployment::query()->get(['id', 'status', 'updated_at', 'closed_at'])->toArray(),
            'checks' => DeploymentCheck::query()->orderBy('id')->get(['id', 'status', 'updated_at', 'verified_at', 'reminded_at', 'escalated_at'])->toArray(),
            'audit' => AuditEntry::query()->count(),
            'outbox' => OutboundEmail::query()->count(),
        ];
    }
}
