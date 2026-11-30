<?php

namespace Tests\Feature\GestionIa;

use App\Mail\GestionIa\CheckFailedNotifier;
use App\Models\AppRequest;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Correction;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\GestionIaToken;
use App\Models\OutboundEmail;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\GestionIa\PanelViewer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G4 U2: a check marked «No funciona» e-mails the owner (every admin) once (kind gia_check_failed): the check, its role,
 * the reason and links to the correction and to the delivery. Never the screenshot, never the verifier's name or e-mail.
 * The panel is called on one host while APP_URL is another. Invented data only.
 */
class GestionIaCheckFailedNoticeTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private const APP_URL = 'https://tracker.example.test';

    private const HOST = 'https://panel-host.example.test';

    private TrackedApp $cartera;

    private Company $segurex;

    private ProjectRole $gerente;

    private Deployment $delivery;

    private DeploymentCheck $check;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Queue::fake();
        Storage::fake('local');
        config(['app.url' => self::APP_URL]);

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);

        User::factory()->admin()->create(['name' => 'Admin Uno', 'email' => 'admin1@example.test']);
        User::factory()->admin()->create(['name' => 'Admin Dos', 'email' => 'admin2@example.test']);
        User::factory()->gerencia()->create(['name' => 'Gerencia Uno', 'email' => 'gerencia@example.test']);

        $this->gerente = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'gerente-cartera', 'name' => 'Gerente de cartera']);
        ProjectRoleMember::factory()->for($this->gerente, 'role')->create(['name' => 'Laura Méndez', 'email' => 'laura@example.test']);

        $this->delivery = Deployment::factory()->for($this->cartera, 'app')->create(['version' => 'b1c2b2e']);
        $this->check = DeploymentCheck::factory()->create([
            'deployment_id' => $this->delivery->id,
            'project_role_id' => $this->gerente->id,
            'role_key' => 'gerente-cartera',
            'position' => 1,
            'text' => 'Abre el informe del mes y revisa el total.',
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function asLaura(): void
    {
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => 'laura@example.test',
            'name' => 'Laura Méndez',
            'tenant_id' => $this->segurex->tenant_id,
            'object_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
            'started_at' => now()->getTimestamp(),
        ]]);
    }

    private function failCheck(?DeploymentCheck $check = null, string $reason = 'El total no coincide con SAP.'): TestResponse
    {
        $url = route('gestion-ia.panel.checks.fail', ['app' => 'APP-61', 'checkId' => ($check ?? $this->check)->id], false);

        return $this->post(self::HOST.$url, ['reason' => $reason, 'image' => UploadedFile::fake()->image('captura-pantalla.png', 40, 30)]);
    }

    /** @return list<string> */
    private function recipients(string $kind = OutboundEmail::KIND_GIA_CHECK_FAILED): array
    {
        return OutboundEmail::query()->where('kind', $kind)->orderBy('recipient')->pluck('recipient')->all();
    }

    private function body(string $recipient): string
    {
        return OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_CHECK_FAILED)->where('recipient', $recipient)->sole()->body_html;
    }

    public function test_a_failed_check_e_mails_the_owner_only_once(): void
    {
        $this->asLaura();
        $this->failCheck()->assertRedirect();

        $check = $this->check->fresh();
        $this->assertSame(DeploymentCheck::STATUS_FAILED, $check->status);
        $this->assertSame(['admin1@example.test', 'admin2@example.test'], $this->recipients());
        $this->assertSame(2, OutboundEmail::query()->count());

        $failed = AuditEntry::query()->where('auditable_id', $check->id)->where('event', 'failed')->sole();
        foreach (OutboundEmail::query()->get() as $row) {
            $this->assertSame('check:'.$check->id.':'.$failed->id, $row->dedupe_key);
            $this->assertSame('Prueba fallida en Gestor de Cartera · b1c2b2e', $row->subject);
            $this->assertSame(['X-Tracker-Kind' => 'gia_check_failed', 'X-Tracker-App' => 'APP-61'], $row->headers);
        }
    }

    public function test_the_e_mail_has_the_check_the_role_the_reason_and_both_links(): void
    {
        $this->asLaura();
        $this->failCheck()->assertRedirect();
        $correction = Correction::query()->sole();

        $html = $this->body('admin2@example.test');
        foreach (['Gestor de Cartera', 'b1c2b2e', 'Abre el informe del mes y revisa el total.', 'Gerente de cartera', 'El total no coincide con SAP.'] as $text) {
            $this->assertStringContainsString(e($text), $html, $text);
        }
        $this->assertStringContainsString('href="'.self::APP_URL.'/apps/APP-61#correccion-'.$correction->id.'"', $html);
        $this->assertStringContainsString('href="'.self::APP_URL.'/gestion-ia/entregas/'.$this->delivery->id.'"', $html);
        foreach (['Laura Méndez', 'laura@example.test', 'Admin Uno', 'Admin Dos'] as $person) {
            $this->assertStringNotContainsString($person, $html, $person);
            $this->assertStringNotContainsString(e($person), $html, $person);
        }
    }

    public function test_the_screenshot_is_never_attached_inlined_or_linked(): void
    {
        $this->asLaura();
        $this->failCheck()->assertRedirect();
        $correction = Correction::query()->sole();
        $this->assertNotNull($correction->image_path);

        $row = OutboundEmail::query()->where('recipient', 'admin1@example.test')->sole();
        $html = $row->body_html;
        $this->assertStringNotContainsString((string) $correction->image_path, $html);
        $this->assertStringNotContainsString(basename((string) $correction->image_path), $html);
        $this->assertStringNotContainsString('captura', $html);
        $this->assertStringNotContainsString('data:image', $html);
        $this->assertStringNotContainsString('cid:', $html);
        $this->assertStringNotContainsString('/imagen', $html);

        preg_match_all('/(?:src|background)="([^"]*)"|url\(\'([^\']*)\'\)/', $html, $images);
        $sources = array_filter(array_merge($images[1], $images[2]));
        $this->assertNotEmpty($sources);
        foreach ($sources as $source) {
            $this->assertContains($source, [self::APP_URL.'/images/brand/logo-segurex-blanco-email.png', self::APP_URL.'/images/brand/email-header-segurex.jpg']);
        }
        preg_match_all('/href="([^"]*)"/', $html, $links);
        foreach ($links[1] as $link) {
            $this->assertStringStartsWith(self::APP_URL.'/', $link);
        }
        $this->assertStringNotContainsString('panel-host.example.test', $html);
    }

    public function test_a_passed_check_e_mails_nobody(): void
    {
        $this->asLaura();
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $this->check->id]))->assertRedirect();

        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_a_failed_requester_check_still_e_mails_the_owner_and_nobody_else(): void
    {
        $member = ProjectRoleMember::query()->where('email', 'laura@example.test')->sole();
        $request = AppRequest::factory()->for($this->cartera, 'app')->create([
            'status' => AppRequest::STATUS_DEPLOYED,
            'requester_member_id' => $member->id,
            'requester_role_id' => $this->gerente->id,
            'requester_tenant_id' => $this->segurex->tenant_id,
            'requester_object_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
        ]);
        $check = DeploymentCheck::factory()->create([
            'deployment_id' => $this->delivery->id,
            'project_role_id' => $this->gerente->id,
            'app_request_id' => $request->id,
            'role_key' => 'gerente-cartera',
            'position' => 2,
            'text' => 'Prueba tu solicitud.',
        ]);

        $this->asLaura();
        $this->failCheck($check)->assertRedirect();

        $this->assertSame(AppRequest::STATUS_DEVELOPMENT, $request->fresh()->status);
        $this->assertSame(['admin1@example.test', 'admin2@example.test'], $this->recipients());
        $this->assertSame([], $this->recipients(OutboundEmail::KIND_GIA_REQUEST));
        $this->assertStringContainsString('Prueba tu solicitud.', $this->body('admin1@example.test'));
    }

    public function test_a_retry_enqueues_nothing_and_a_reset_then_new_failure_notifies_again(): void
    {
        $this->asLaura();
        $this->failCheck()->assertRedirect();
        $this->assertSame(2, OutboundEmail::query()->count());

        $failed = AuditEntry::query()->where('event', 'failed')->sole();
        $this->assertSame([], app(CheckFailedNotifier::class)->notify($this->check->fresh(), (int) $failed->id));
        $this->assertSame(2, OutboundEmail::query()->count());

        $admin = User::query()->where('email', 'admin1@example.test')->sole();
        $this->signIn($admin, $this->segurex);
        $this->put(route('gestion-ia.deployments.checks.reset', ['deploymentId' => $this->delivery->id, 'checkId' => $this->check->id]))->assertRedirect();
        $this->assertSame(DeploymentCheck::STATUS_PENDING, $this->check->fresh()->status);

        $this->travel(5)->minutes();
        $this->asLaura();
        $this->failCheck()->assertRedirect();

        $this->assertSame(4, OutboundEmail::query()->count());
        $this->assertSame(2, OutboundEmail::query()->distinct()->count('dedupe_key'));
    }

    public function test_a_reset_and_a_new_failure_in_the_same_second_notify_again(): void
    {
        $this->travelTo(now()->startOfSecond());

        $this->asLaura();
        $this->failCheck()->assertRedirect();

        $admin = User::query()->where('email', 'admin1@example.test')->sole();
        $this->signIn($admin, $this->segurex);
        $this->put(route('gestion-ia.deployments.checks.reset', ['deploymentId' => $this->delivery->id, 'checkId' => $this->check->id]))->assertRedirect();

        $this->asLaura();
        $this->failCheck()->assertRedirect();

        $this->assertSame(4, OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_CHECK_FAILED)->count());
        $this->assertSame(2, OutboundEmail::query()->distinct()->count('dedupe_key'));
    }

    public function test_nothing_is_enqueued_when_the_failure_rolls_back(): void
    {
        // The notifier runs before the delivery's «closed» entry: failing that entry rolls the whole verification back.
        AuditEntry::creating(function (): void {
            if (OutboundEmail::query()->exists()) {
                throw new RuntimeException('forced failure after the notifier');
            }
        });

        $this->asLaura();
        $this->withoutExceptionHandling();

        try {
            $this->failCheck();
            $this->fail('The forced failure did not happen.');
        } catch (RuntimeException $e) {
            $this->assertSame('forced failure after the notifier', $e->getMessage());
        }

        $this->assertSame(DeploymentCheck::STATUS_PENDING, $this->check->fresh()->status);
        $this->assertSame(0, Correction::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_a_render_failure_is_logged_by_class_and_never_blocks_the_failure(): void
    {
        Log::spy();
        View::composer('emails.gestion-ia.check-failed', fn () => throw new RuntimeException('secret detail laura@example.test'));

        $this->asLaura();
        $this->failCheck()->assertRedirect();

        $this->assertSame(DeploymentCheck::STATUS_FAILED, $this->check->fresh()->status);
        $this->assertSame(0, OutboundEmail::query()->count());
        Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context): bool {
            $this->assertStringNotContainsString('laura@example.test', json_encode($context));

            return ($context['exception'] ?? null) === RuntimeException::class;
        })->atLeast()->once();
    }

    public function test_the_reason_and_the_check_text_are_escaped(): void
    {
        $evil = '<script>alert(1)</script><a href="https://evil.example.test">x</a>';
        $this->check->forceFill(['text' => 'K '.$evil])->save();

        $this->asLaura();
        $this->failCheck(null, 'R '.$evil)->assertRedirect();

        $this->assertSame(2, OutboundEmail::query()->count());
        foreach (OutboundEmail::query()->get() as $row) {
            $this->assertStringNotContainsString('<script', $row->body_html);
            $this->assertStringNotContainsString('href="https://evil', $row->body_html);
            $this->assertStringContainsString('&lt;script&gt;', $row->body_html);
        }
    }

    public function test_a_get_on_each_e_mailed_link_changes_nothing_and_the_bridge_token_reaches_none(): void
    {
        $this->asLaura();
        $this->failCheck()->assertRedirect();
        preg_match_all('/<a [^>]*href="([^"]+)"/', $this->body('admin1@example.test'), $links);
        $links = array_values(array_unique($links[1]));
        $this->assertCount(2, $links);
        [$bridge] = GestionIaToken::issueBridge('Puente del centro');
        $before = $this->snapshot();

        foreach ($links as $link) {
            $this->flushSession();
            $this->withHeaders(['Authorization' => 'Bearer '.$bridge])->get($link)->assertRedirect('/login');
        }

        $this->assertEquals($before, $this->snapshot());

        // Signing in writes its own history entry: the snapshot is taken again once signed in.
        $admin = User::query()->where('email', 'admin1@example.test')->sole();
        $this->signIn($admin, $this->segurex);
        $signedIn = $this->snapshot();
        foreach ($links as $link) {
            $this->get($link)->assertOk();
        }

        $this->assertEquals($signedIn, $this->snapshot());
        $this->assertSame($before['checks'], $signedIn['checks']);
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'deployments' => Deployment::query()->get(['id', 'status', 'updated_at', 'closed_at'])->toArray(),
            'checks' => DeploymentCheck::query()->orderBy('id')->get(['id', 'status', 'updated_at', 'verified_at'])->toArray(),
            'corrections' => Correction::query()->get(['id', 'status', 'stage', 'updated_at'])->toArray(),
            'audit' => AuditEntry::query()->count(),
            'outbox' => OutboundEmail::query()->count(),
        ];
    }
}
