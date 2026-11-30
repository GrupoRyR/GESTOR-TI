<?php

namespace Tests\Feature\GestionIa;

use App\Jobs\SendOutboundEmail;
use App\Mail\GestionIa\DeliveryNotifier;
use App\Models\AppRequest;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\GestionIaToken;
use App\Models\OutboundEmail;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\GestionIa\PanelViewer;
use App\Support\GestionIa\ReceiveDeployment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G4 U1: a new delivery e-mails each audience once (kind gia_delivery). The owner (every admin) gets everything, each area
 * person only what changed and their own checks, TI y seguridad the same plus the technical report; a rolled-back delivery
 * tells the owner only. The API is called on one host while APP_URL is another, so the links prove where they come from.
 * Invented data only.
 */
class GestionIaDeliveryNoticeTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private const APP_URL = 'https://tracker.example.test';

    /** The host the API call arrives on: never the one the links use. */
    private const API = 'https://api-host.example.test/api/v1/gestion-ia/deployments';

    private TrackedApp $cartera;

    private string $token;

    private Company $segurex;

    private ProjectRole $gerente;

    private ProjectRole $analista;

    private ProjectRole $ti;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Queue::fake();
        RateLimiter::clear('gestion-ia-failed:127.0.0.1');
        config(['app.url' => self::APP_URL, 'gestion_ia.require_https' => true]);

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        [$this->token] = GestionIaToken::issueForApp($this->cartera, 'Coordinador');

        User::factory()->admin()->create(['name' => 'Admin Uno', 'email' => 'admin1@example.test']);
        User::factory()->admin()->create(['name' => 'Admin Dos', 'email' => 'Admin2@Example.test']);
        User::factory()->admin()->create(['name' => 'Admin Roto', 'email' => 'not-an-address']);
        User::factory()->gerencia()->create(['name' => 'Gerencia Uno', 'email' => 'gerencia@example.test']);

        $this->gerente = $this->role('gerente-cartera', 'Gerente de cartera');
        $this->analista = $this->role('analista-cartera', 'Analista de cartera');
        $this->ti = $this->role('ti-seguridad', 'TI y seguridad');
        $compras = $this->role('compras', 'Compras');

        $this->member($this->gerente, 'Laura Méndez', 'laura@example.test');
        $this->member($this->analista, 'Laura Méndez', 'laura@example.test');
        $this->member($this->gerente, 'Admin Uno', 'ADMIN1@example.test');
        $this->member($this->analista, 'Andrés Pineda', 'andres@example.test');
        $this->member($this->ti, 'Tomás Rueda', 'tomas@example.test');
        $this->member($compras, 'Paula Gil', 'paula@example.test');
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function role(string $key, string $name): ProjectRole
    {
        return ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => $key, 'name' => $name]);
    }

    private function member(ProjectRole $role, string $name, string $email): void
    {
        ProjectRoleMember::factory()->for($role, 'role')->create(['name' => $name, 'email' => $email]);
    }

    /** @return array<string, mixed> */
    private function record(array $extra = []): array
    {
        return array_merge([
            'id' => '20261127-1530-cartera-b1c2b2e',
            'office' => 'cartera',
            'date' => '2026-11-27T20:30:00Z',
            'version' => 'b1c2b2e',
            'previous' => '6a9323c',
            'prs' => [96],
            'url' => 'https://cartera.example.test',
            'result' => 'ok',
            'summary' => 'Totales del informe comparados con SAP',
            'qa_before' => ['tests' => 'ok', 'ci' => 'ok'],
            'qa_after' => ['smoke' => 'ok'],
            'audiences' => ['gerente-cartera', 'ti-seguridad'],
            'changes' => 'El informe del mes compara su total con SAP.',
            'checks' => [
                ['role' => 'gerente-cartera', 'text' => 'Abre el informe del mes y revisa el total.'],
                ['role' => 'gerente-cartera', 'text' => 'Filtra por asesor.'],
                ['role' => 'analista-cartera', 'text' => 'Busca un cliente por NIT.'],
            ],
            'technical_report' => '148 pruebas en verde.',
        ], $extra);
    }

    /** @param array<string, mixed> $record */
    private function send(array $record): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token])
            ->json('POST', self::API, $record, ['HTTPS' => 'on']);
    }

    /** @return list<string> */
    private function recipients(): array
    {
        return OutboundEmail::query()->orderBy('recipient')->pluck('recipient')->all();
    }

    private function body(string $recipient): string
    {
        return OutboundEmail::query()->where('recipient', $recipient)->sole()->body_html;
    }

    // ---- Who receives what ------------------------------------------------------------------------------------------

    public function test_a_new_delivery_e_mails_owner_area_and_ti_once_per_person(): void
    {
        $this->send($this->record())->assertCreated();

        $deployment = Deployment::query()->sole();
        // Andrés is only in analista-cartera, which is not in the audiences; Paula's role has no checks.
        $this->assertSame(['admin1@example.test', 'admin2@example.test', 'laura@example.test', 'tomas@example.test'], $this->recipients());

        foreach (OutboundEmail::query()->get() as $row) {
            $this->assertSame(OutboundEmail::KIND_GIA_DELIVERY, $row->kind);
            $this->assertSame('deployment:'.$deployment->id, $row->dedupe_key);
            $this->assertSame('Nueva entrega de Gestor de Cartera · b1c2b2e', $row->subject);
            $this->assertSame(['X-Tracker-Kind' => 'gia_delivery', 'X-Tracker-App' => 'APP-61'], $row->headers);
        }
        Queue::assertPushed(SendOutboundEmail::class, 4);
    }

    public function test_the_owner_gets_everything_with_a_link_to_the_delivery(): void
    {
        $this->send($this->record())->assertCreated();
        $id = Deployment::query()->sole()->id;

        $html = $this->body('admin2@example.test');
        foreach (['b1c2b2e', '6a9323c', 'Totales del informe comparados con SAP', 'El informe del mes compara su total con SAP.',
            'Abre el informe del mes y revisa el total.', 'Filtra por asesor.', 'Busca un cliente por NIT.', 'Gerente de cartera',
            'Analista de cartera', '148 pruebas en verde.', 'smoke', '27/11/2026 15:30'] as $text) {
            $this->assertStringContainsString(e($text), $html, $text);
        }
        $this->assertStringContainsString('href="'.self::APP_URL.'/gestion-ia/entregas/'.$id.'"', $html);
        $this->assertNoPeople($html);
    }

    public function test_an_admin_who_is_also_an_area_member_gets_only_the_owner_e_mail(): void
    {
        $this->send($this->record())->assertCreated();

        $html = $this->body('admin1@example.test');
        $this->assertStringContainsString('/gestion-ia/entregas/', $html);
        $this->assertStringContainsString('Busca un cliente por NIT.', $html);
    }

    public function test_an_area_person_sees_only_their_own_checks_and_nobody_else(): void
    {
        $this->send($this->record())->assertCreated();

        $html = $this->body('laura@example.test');
        $this->assertStringContainsString('El informe del mes compara su total con SAP.', $html);
        $this->assertStringContainsString('Abre el informe del mes y revisa el total.', $html);
        $this->assertStringContainsString('Filtra por asesor.', $html);
        $this->assertStringNotContainsString('Busca un cliente por NIT.', $html);
        $this->assertStringNotContainsString('148 pruebas en verde.', $html);
        $this->assertStringNotContainsString('/gestion-ia/entregas/', $html);
        $this->assertStringContainsString('href="'.self::APP_URL.'/gestion-ia/panel/APP-61"', $html);
        $this->assertNoPeople($html);
    }

    public function test_ti_gets_the_area_content_plus_the_technical_report(): void
    {
        $this->send($this->record())->assertCreated();

        $html = $this->body('tomas@example.test');
        $this->assertStringContainsString('El informe del mes compara su total con SAP.', $html);
        $this->assertStringContainsString('148 pruebas en verde.', $html);
        $this->assertStringNotContainsString('Abre el informe del mes y revisa el total.', $html);
        $this->assertStringNotContainsString('Busca un cliente por NIT.', $html);
        $this->assertStringContainsString('href="'.self::APP_URL.'/gestion-ia/panel/APP-61"', $html);
        $this->assertNoPeople($html);
    }

    public function test_ti_also_sees_its_own_checks(): void
    {
        $record = $this->record();
        $record['checks'][] = ['role' => 'ti-seguridad', 'text' => 'Revisa los encabezados de seguridad.'];
        $this->send($record)->assertCreated();

        $html = $this->body('tomas@example.test');
        $this->assertStringContainsString('Revisa los encabezados de seguridad.', $html);
        $this->assertStringContainsString('148 pruebas en verde.', $html);
        $this->assertStringNotContainsString('Filtra por asesor.', $html);
    }

    public function test_empty_or_missing_audiences_count_every_role_with_checks(): void
    {
        foreach (['empty' => ['audiences' => []], 'missing' => ['audiences' => null]] as $case => $extra) {
            OutboundEmail::query()->delete();
            Deployment::query()->delete();

            $this->send($this->record($extra + ['id' => '20261127-1530-cartera-'.$case]))->assertCreated();

            $this->assertSame(['admin1@example.test', 'admin2@example.test', 'andres@example.test', 'laura@example.test', 'tomas@example.test'], $this->recipients(), $case);
            $laura = $this->body('laura@example.test');
            $this->assertStringContainsString('Abre el informe del mes y revisa el total.', $laura);
            $this->assertStringContainsString('Busca un cliente por NIT.', $laura);
            $andres = $this->body('andres@example.test');
            $this->assertStringContainsString('Busca un cliente por NIT.', $andres);
            $this->assertStringNotContainsString('Filtra por asesor.', $andres);
            $this->assertStringNotContainsString('148 pruebas en verde.', $andres);
        }
    }

    public function test_a_requesters_check_is_not_listed_to_the_rest_of_its_role(): void
    {
        $request = AppRequest::factory()->status(AppRequest::STATUS_DEVELOPMENT)->create([
            'app_id' => $this->cartera->id, 'requester_role_id' => $this->analista->id, 'title' => 'Aviso privado de mora',
        ]);

        $this->send($this->record(['audiences' => [], 'requests' => [$request->ref]]))->assertCreated();

        $this->assertStringNotContainsString('Aviso privado de mora', $this->body('andres@example.test'));
        $this->assertStringNotContainsString('Aviso privado de mora', $this->body('laura@example.test'));
        $this->assertStringContainsString('Aviso privado de mora', $this->body('admin2@example.test'));
    }

    public function test_a_rolled_back_delivery_tells_the_owner_only(): void
    {
        $this->send($this->record(['result' => 'rolled_back']))->assertCreated();

        $this->assertSame(['admin1@example.test', 'admin2@example.test'], $this->recipients());
        $row = OutboundEmail::query()->where('recipient', 'admin2@example.test')->sole();
        $this->assertSame(OutboundEmail::KIND_GIA_DELIVERY, $row->kind);
        $this->assertSame('Vuelta atrás en Gestor de Cartera · b1c2b2e', $row->subject);
        $this->assertStringContainsString('Vuelta atrás', $row->body_html);
    }

    public function test_a_good_delivery_without_checks_e_mails_nobody(): void
    {
        $this->send($this->record(['checks' => []]))->assertCreated();

        $this->assertSame([], $this->recipients());
    }

    public function test_no_admins_and_no_members_enqueue_nothing_and_still_deliver(): void
    {
        User::query()->delete();
        ProjectRoleMember::query()->delete();

        $this->send($this->record())->assertCreated();

        $this->assertSame(1, Deployment::query()->count());
        $this->assertSame([], $this->recipients());
    }

    // ---- Idempotency and the transaction -----------------------------------------------------------------------------

    public function test_a_replay_and_a_retried_notifier_enqueue_nothing_new(): void
    {
        $this->send($this->record())->assertCreated();
        $this->send($this->record())->assertOk();

        $this->assertSame(4, OutboundEmail::query()->count());
        $this->assertSame([], app(DeliveryNotifier::class)->notify(Deployment::query()->sole()));
        $this->assertSame(4, OutboundEmail::query()->count());
        Queue::assertPushed(SendOutboundEmail::class, 4);
    }

    public function test_nothing_is_enqueued_when_the_delivery_rolls_back(): void
    {
        // The notifier runs before the delivery's own audit entry: failing that entry rolls the whole delivery back.
        AuditEntry::creating(function (): void {
            if (OutboundEmail::query()->exists()) {
                throw new RuntimeException('forced failure after the notifier');
            }
        });

        try {
            app(ReceiveDeployment::class)->handle($this->cartera, $this->record());
            $this->fail('The forced failure did not happen.');
        } catch (RuntimeException $e) {
            $this->assertSame('forced failure after the notifier', $e->getMessage());
        }

        $this->assertSame(0, Deployment::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_a_render_failure_is_logged_by_class_and_never_blocks_the_delivery(): void
    {
        Log::spy();
        View::composer('emails.gestion-ia.delivery', fn () => throw new RuntimeException('secret detail laura@example.test'));

        $this->send($this->record())->assertCreated();

        $this->assertSame(1, Deployment::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context): bool {
            $this->assertStringNotContainsString('laura@example.test', json_encode($context));
            $this->assertStringNotContainsString('secret detail', json_encode($context));

            return ($context['exception'] ?? null) === RuntimeException::class;
        })->atLeast()->once();
    }

    // ---- Content safety ---------------------------------------------------------------------------------------------

    public function test_record_texts_are_escaped_in_the_body(): void
    {
        $evil = '<script>alert(1)</script><a href="https://evil.example.test">x</a>';
        $this->send($this->record([
            'summary' => 'S '.$evil,
            'changes' => 'C '.$evil,
            'technical_report' => 'T <img src="https://evil.example.test/p.png">',
            'checks' => [['role' => 'gerente-cartera', 'text' => 'K '.$evil]],
        ]))->assertCreated();

        $this->assertSame(4, OutboundEmail::query()->count());
        foreach (OutboundEmail::query()->get() as $row) {
            $this->assertStringNotContainsString('<script', $row->body_html);
            $this->assertStringNotContainsString('<img src="https://evil', $row->body_html);
            $this->assertStringNotContainsString('href="https://evil', $row->body_html);
            $this->assertStringContainsString('&lt;script&gt;', $row->body_html);
        }
    }

    public function test_links_and_images_come_only_from_app_url(): void
    {
        $this->send($this->record())->assertCreated();
        $this->assertSame(4, OutboundEmail::query()->count());

        foreach (OutboundEmail::query()->get() as $row) {
            $html = $row->body_html;
            $this->assertStringNotContainsString('api-host.example.test', $html);

            preg_match_all('/href="([^"]*)"/', $html, $links);
            $this->assertNotEmpty($links[1]);
            foreach ($links[1] as $link) {
                $this->assertStringStartsWith(self::APP_URL.'/', $link);
            }

            preg_match_all('/(?:src|background)="([^"]*)"|url\(\'([^\']*)\'\)/', $html, $images);
            $sources = array_filter(array_merge($images[1], $images[2]));
            $this->assertNotEmpty($sources);
            foreach ($sources as $source) {
                $this->assertContains($source, [self::APP_URL.'/images/brand/logo-segurex-blanco-email.png', self::APP_URL.'/images/brand/email-header-segurex.jpg']);
            }
        }
    }

    public function test_a_get_on_each_e_mailed_link_changes_nothing(): void
    {
        $this->send($this->record())->assertCreated();
        $deployment = Deployment::query()->sole();

        $owner = $this->firstLink($this->body('admin2@example.test'));
        $area = $this->firstLink($this->body('laura@example.test'));
        $before = $this->snapshot();

        $admin = User::query()->where('email', 'admin1@example.test')->sole();
        $this->signIn($admin, $this->segurex);
        $this->get($owner)->assertOk();

        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => 'laura@example.test',
            'name' => 'Laura Méndez',
            'tenant_id' => $this->segurex->tenant_id,
            'object_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
            'started_at' => now()->getTimestamp(),
        ]]);
        $this->get($area)->assertOk()->assertSee('Abre el informe del mes y revisa el total.');

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(Deployment::STATUS_OPEN, $deployment->fresh()->status);
    }

    private function firstLink(string $html): string
    {
        preg_match('/<a href="([^"]+)"/', $html, $match);

        return $match[1];
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'deployments' => Deployment::query()->get(['id', 'status', 'updated_at', 'closed_at'])->toArray(),
            'checks' => DeploymentCheck::query()->orderBy('id')->get(['id', 'status', 'updated_at', 'verified_at'])->toArray(),
            'audit' => AuditEntry::query()->count(),
            'outbox' => OutboundEmail::query()->count(),
        ];
    }

    private function assertNoPeople(string $html): void
    {
        foreach (['andres@example.test', 'tomas@example.test', 'paula@example.test', 'gerencia@example.test', 'Andrés Pineda', 'Tomás Rueda', 'Paula Gil', 'Laura Méndez', 'Admin Dos', 'Admin Uno'] as $person) {
            $this->assertStringNotContainsString(e($person), $html, $person);
            $this->assertStringNotContainsString($person, $html, $person);
        }
    }
}
