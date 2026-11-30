<?php

namespace Tests\Feature\GestionIa;

use App\Models\Company;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Support\GestionIa\PanelViewer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\TestCase;

/**
 * G2: only the panel page may be framed, and only by the configured host origins (GESTION_IA_EMBED_ORIGINS); every other
 * response keeps X-Frame-Options DENY and frame-ancestors 'none'. The host origin the panel talks to by postMessage is
 * one of that list or nothing. Invented hosts only.
 */
class GestionIaFramingTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        config([
            'gestion_ia.embed_origins' => 'https://cartera.example.test, https://otra.example.test',
            'gestion_ia.site' => 'example.test',
            'app.url' => 'https://tracker.example.test',
        ]);

        $company = Company::factory()->create(['tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $app = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $role = ProjectRole::factory()->for($app, 'app')->create();
        ProjectRoleMember::factory()->for($role, 'role')->create(['email' => 'laura@example.test']);
        $this->companyTenant = $company->tenant_id;
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private string $companyTenant;

    private function frameAncestors(string $csp): ?string
    {
        foreach (explode(';', $csp) as $directive) {
            $directive = trim($directive);
            if (str_starts_with($directive, 'frame-ancestors ')) {
                return substr($directive, strlen('frame-ancestors '));
            }
        }

        return null;
    }

    public function test_the_panel_may_be_framed_only_by_the_configured_origins(): void
    {
        $response = $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk();

        $this->assertFalse($response->headers->has('X-Frame-Options'));
        $this->assertSame('https://cartera.example.test https://otra.example.test', $this->frameAncestors((string) $response->headers->get('Content-Security-Policy')));
        $this->assertSame('same-origin', $response->headers->get('Cross-Origin-Opener-Policy'));
    }

    public function test_the_panel_of_a_signed_in_member_is_framed_the_same_way(): void
    {
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => 'laura@example.test', 'name' => 'Laura', 'tenant_id' => $this->companyTenant,
            'object_id' => 'aaaaaaaa-1111-4111-8111-111111111111', 'started_at' => now()->getTimestamp(),
        ]]);

        $response = $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk();
        $this->assertFalse($response->headers->has('X-Frame-Options'));
        $this->assertSame('https://cartera.example.test https://otra.example.test', $this->frameAncestors((string) $response->headers->get('Content-Security-Policy')));
    }

    public function test_without_configured_origins_the_panel_cannot_be_framed(): void
    {
        config(['gestion_ia.embed_origins' => '']);

        $response = $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk();
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame("'none'", $this->frameAncestors((string) $response->headers->get('Content-Security-Policy')));
    }

    public function test_every_other_response_keeps_deny(): void
    {
        $responses = [
            $this->get('/login'),
            $this->get('/'),
            $this->get('/gestion-ia'),
            $this->get(route('gestion-ia.panel.status', 'APP-61')),
            $this->get(route('gestion-ia.panel.done', 'APP-61')),
            $this->get(route('gestion-ia.panel.sign-in', 'APP-61')),
            $this->get('/no-existe'),
            // G3: the screenshot of a request is never framed, and B3 is a Tracker screen like any other.
            $this->get(route('gestion-ia.panel.requests.image', ['app' => 'APP-61', 'ref' => 'S-0123456789'])),
            $this->get('/gestion-ia/solicitudes'),
        ];

        foreach ($responses as $response) {
            $this->assertSame('DENY', $response->headers->get('X-Frame-Options'), 'Status '.$response->getStatusCode());
            $this->assertSame("'none'", $this->frameAncestors((string) $response->headers->get('Content-Security-Policy')));
        }
    }

    public function test_entries_that_are_not_plain_origins_are_dropped(): void
    {
        config(['gestion_ia.embed_origins' => "https://ok.example.test,https://a.example.test; script-src *,*,https://x.example.test/path,http://plain.example.test,'self',https://ok.example.test,http://localhost:5173"]);

        $response = $this->get(route('gestion-ia.panel.show', 'APP-61'));
        $this->assertSame('https://ok.example.test http://localhost:5173', $this->frameAncestors((string) $response->headers->get('Content-Security-Policy')));
    }

    public function test_the_panel_talks_only_to_a_configured_host_origin(): void
    {
        $this->get(route('gestion-ia.panel.show', ['app' => 'APP-61', 'origen' => 'https://cartera.example.test']))
            ->assertOk()->assertSee('data-host-origin="https://cartera.example.test"', false);

        foreach (['https://evil.example.test', 'https://cartera.example.test.evil.test', '*', 'null', ''] as $origin) {
            $this->get(route('gestion-ia.panel.show', ['app' => 'APP-61', 'origen' => $origin]))
                ->assertOk()->assertDontSee('data-host-origin', false);
        }
    }

    public function test_the_answers_a_framed_panel_form_can_get_are_framable_too(): void
    {
        // A refused or unknown verification (403 for a guest, 404 for an unknown app) shows its page inside the iframe
        // instead of the browser's «refused to connect».
        $responses = [
            $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => 1])),
            $this->post('/gestion-ia/panel/APP-999/pruebas/1/funciona'),
            $this->get('/gestion-ia/panel/APP-999'),
        ];

        foreach ($responses as $response) {
            $this->assertFalse($response->headers->has('X-Frame-Options'), 'Status '.$response->getStatusCode());
            $this->assertSame('https://cartera.example.test https://otra.example.test', $this->frameAncestors((string) $response->headers->get('Content-Security-Policy')));
        }
    }

    public function test_plain_http_local_origins_are_dropped_in_production(): void
    {
        config(['app.env' => 'production', 'gestion_ia.embed_origins' => 'http://localhost:5173,https://cartera.example.test']);

        $response = $this->get(route('gestion-ia.panel.show', 'APP-61'));
        $this->assertSame('https://cartera.example.test', $this->frameAncestors((string) $response->headers->get('Content-Security-Policy')));
    }

    public function test_the_requests_pages_and_their_form_answers_are_framable(): void
    {
        // G3: «Mis solicitudes», the request forms and «Por aprobar» live in the same iframe as the panel.
        $ref = 'S-0123456789';
        $responses = [
            $this->get(route('gestion-ia.panel.requests.index', 'APP-61')),
            $this->get(route('gestion-ia.panel.requests.create', 'APP-61')),
            $this->get(route('gestion-ia.panel.requests.show', ['app' => 'APP-61', 'ref' => $ref])),
            $this->post(route('gestion-ia.panel.requests.store', 'APP-61')),
            $this->post(route('gestion-ia.panel.requests.answer', ['app' => 'APP-61', 'ref' => $ref])),
            $this->get(route('gestion-ia.panel.approvals.index', 'APP-61')),
            $this->post(route('gestion-ia.panel.approvals.approve', ['app' => 'APP-61', 'ref' => $ref])),
            $this->post(route('gestion-ia.panel.approvals.reject', ['app' => 'APP-61', 'ref' => $ref])),
        ];

        foreach ($responses as $response) {
            $this->assertFalse($response->headers->has('X-Frame-Options'), 'Status '.$response->getStatusCode());
            $this->assertSame('https://cartera.example.test https://otra.example.test', $this->frameAncestors((string) $response->headers->get('Content-Security-Policy')));
        }
    }
}
