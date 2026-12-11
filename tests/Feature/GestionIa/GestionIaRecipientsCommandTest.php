<?php

namespace Tests\Feature\GestionIa;

use App\Models\OutboundEmail;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * G4 U3: `gestion-ia:recipients {app}` shows, read-only, who would get each Gestión IA notice of one app: the admins
 * (owner), the TI y seguridad members, each area role's members, the approvers, and «the requester» for request notices.
 */
class GestionIaRecipientsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $otra = TrackedApp::factory()->create(['code' => 'APP-62', 'name' => 'Otra app']);

        User::factory()->admin()->create(['email' => 'admin1@example.test']);
        User::factory()->admin()->create(['email' => 'not-an-address']);
        User::factory()->gerencia()->create(['email' => 'gerencia@example.test']);

        $gerente = ProjectRole::factory()->for($cartera, 'app')->create(['key' => 'gerente-cartera', 'name' => 'Gerente de cartera', 'is_approver' => true]);
        $ti = ProjectRole::factory()->for($cartera, 'app')->create(['key' => 'ti-seguridad', 'name' => 'TI y seguridad']);
        $ajena = ProjectRole::factory()->for($otra, 'app')->create(['key' => 'gerente-cartera', 'name' => 'Gerente ajeno']);

        ProjectRoleMember::factory()->for($gerente, 'role')->create(['email' => 'Laura@Example.test']);
        ProjectRoleMember::factory()->for($ti, 'role')->create(['email' => 'tomas@example.test']);
        ProjectRoleMember::factory()->for($ajena, 'role')->create(['email' => 'ajeno@example.test']);
    }

    public function test_it_lists_who_would_get_each_notice_of_the_app(): void
    {
        $this->assertSame(0, Artisan::call('gestion-ia:recipients', ['app' => 'APP-61']));
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/gia_delivery.*Owner \(admins\).*admin1@example\.test/', $output);
        $this->assertMatchesRegularExpression('/gia_escalation.*Owner \(admins\).*admin1@example\.test/', $output);
        $this->assertMatchesRegularExpression('/gia_bridge_silent.*Owner \(admins\).*admin1@example\.test/', $output);
        $this->assertMatchesRegularExpression('/TI: TI y seguridad.*tomas@example\.test/', $output);
        $this->assertMatchesRegularExpression('/Area: Gerente de cartera.*laura@example\.test/', $output);
        $this->assertMatchesRegularExpression('/por_aprobar.*Approver: Gerente de cartera.*laura@example\.test/', $output);
        $this->assertMatchesRegularExpression('/con_preguntas.*Requester/', $output);
        $this->assertStringNotContainsString('ajeno@example.test', $output);
        $this->assertStringNotContainsString('Gerente ajeno', $output);
        $this->assertStringNotContainsString('gerencia@example.test', $output);
        $this->assertStringNotContainsString('not-an-address', $output);
    }

    public function test_it_is_read_only(): void
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        Artisan::call('gestion-ia:recipients', ['app' => 'APP-61']);

        $this->assertSame([], $writes);
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_it_refuses_an_unknown_app(): void
    {
        $this->assertSame(1, Artisan::call('gestion-ia:recipients', ['app' => 'APP-99']));

        $this->assertStringContainsString('No app with code "APP-99"', Artisan::output());
    }
}
