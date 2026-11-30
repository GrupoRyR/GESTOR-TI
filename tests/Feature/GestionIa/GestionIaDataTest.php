<?php

namespace Tests\Feature\GestionIa;

use App\Models\AuditEntry;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\GestionIaToken;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Support\Audit\AuditTimeline;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Gestión IA tables: columns, unique keys, the one-approver rule, the e-mail normalisation, cascades and the audit
 * entries the models write. Invented values only.
 */
class GestionIaDataTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function tables(): array
    {
        return [
            'deployments' => ['deployments', [
                'id', 'app_id', 'external_id', 'office', 'version', 'previous_version', 'prs', 'url', 'result', 'summary',
                'qa_before', 'qa_after', 'audiences', 'changes', 'technical_report', 'payload_hash', 'deployed_at', 'status',
                'closed_at', 'created_at', 'updated_at',
            ]],
            'deployment_checks' => ['deployment_checks', [
                'id', 'deployment_id', 'project_role_id', 'role_key', 'position', 'text', 'status', 'verified_by', 'verified_at',
                'failure_reason', 'image_path', 'image_mime', 'correction_id', 'reminded_at', 'escalated_at',
            ]],
            'project_roles' => ['project_roles', ['id', 'app_id', 'key', 'name', 'is_approver']],
            'project_role_members' => ['project_role_members', ['id', 'project_role_id', 'name', 'email']],
            'gestion_ia_tokens' => ['gestion_ia_tokens', ['id', 'scope', 'app_id', 'name', 'token_hash', 'last_used_at', 'revoked_at']],
        ];
    }

    /** @param list<string> $columns */
    #[DataProvider('tables')]
    public function test_the_table_has_its_columns(string $table, array $columns): void
    {
        $this->assertTrue(Schema::hasTable($table), $table);
        $this->assertTrue(Schema::hasColumns($table, $columns), $table.' is missing a column');
    }

    public function test_a_role_key_is_unique_inside_an_app_only(): void
    {
        $app = TrackedApp::factory()->create();
        ProjectRole::factory()->for($app, 'app')->create(['key' => 'gerente-cartera']);
        ProjectRole::factory()->create(['key' => 'gerente-cartera']);

        $this->expectException(UniqueConstraintViolationException::class);
        ProjectRole::factory()->for($app, 'app')->create(['key' => 'gerente-cartera']);
    }

    public function test_an_external_id_is_unique_inside_an_app_only(): void
    {
        $app = TrackedApp::factory()->create();
        Deployment::factory()->for($app, 'app')->create(['external_id' => 'dep-1']);
        Deployment::factory()->create(['external_id' => 'dep-1']);

        $this->expectException(UniqueConstraintViolationException::class);
        Deployment::factory()->for($app, 'app')->create(['external_id' => 'dep-1']);
    }

    public function test_only_one_role_of_an_app_is_the_approver(): void
    {
        $app = TrackedApp::factory()->create();
        $other = ProjectRole::factory()->approver()->create();
        $first = ProjectRole::factory()->for($app, 'app')->create();
        $second = ProjectRole::factory()->for($app, 'app')->create();

        $first->makeApprover();
        $second->makeApprover();

        $this->assertFalse($first->refresh()->is_approver);
        $this->assertTrue($second->refresh()->is_approver);
        $this->assertSame(1, ProjectRole::query()->where('app_id', $app->id)->where('is_approver', true)->count());
        // Another app keeps its own approver.
        $this->assertTrue($other->refresh()->is_approver);
    }

    public function test_a_member_email_is_normalised_and_unique_inside_its_role(): void
    {
        $role = ProjectRole::factory()->create();
        $member = ProjectRoleMember::factory()->for($role, 'role')->create(['email' => '  Laura.Mendez@Example.TEST ']);

        $this->assertSame('laura.mendez@example.test', $member->refresh()->email);
        ProjectRoleMember::factory()->create(['email' => 'laura.mendez@example.test']);

        $this->expectException(UniqueConstraintViolationException::class);
        ProjectRoleMember::factory()->for($role, 'role')->create(['email' => 'LAURA.MENDEZ@example.test']);
    }

    public function test_deleting_a_role_removes_its_people_and_leaves_its_checks_without_role(): void
    {
        $role = ProjectRole::factory()->create(['key' => 'analista']);
        ProjectRoleMember::factory()->for($role, 'role')->create();
        $check = DeploymentCheck::factory()->create(['project_role_id' => $role->id, 'role_key' => 'analista']);

        $role->delete();

        $this->assertSame(0, ProjectRoleMember::query()->count());
        $check->refresh();
        $this->assertNull($check->project_role_id);
        $this->assertSame('analista', $check->role_key);
    }

    public function test_role_and_member_changes_are_audited_by_name_without_email(): void
    {
        $app = TrackedApp::factory()->create();
        $role = ProjectRole::factory()->for($app, 'app')->create(['key' => 'gerente', 'name' => 'Gerente']);
        $member = ProjectRoleMember::factory()->for($role, 'role')->create(['name' => 'Laura Méndez', 'email' => 'laura@example.test']);
        $role->makeApprover();
        $member->delete();

        $types = [(new ProjectRole)->getMorphClass(), (new ProjectRoleMember)->getMorphClass()];
        $events = AuditEntry::query()->where('app_id', $app->id)->whereIn('auditable_type', $types)->orderBy('id')->pluck('event')->all();
        $this->assertSame(['created', 'created', 'approver_set', 'deleted'], $events);

        foreach (AuditEntry::query()->where('app_id', $app->id)->get() as $entry) {
            $this->assertStringNotContainsString('laura@example.test', json_encode([$entry->old_values, $entry->new_values]));
        }
    }

    public function test_a_token_stores_only_its_hash_and_audits_create_and_revoke(): void
    {
        $app = TrackedApp::factory()->create();
        [$plain, $token] = GestionIaToken::issueForApp($app, 'Coordinador');

        $this->assertStringStartsWith('trk_gia_', $plain);
        $this->assertSame(72, strlen($plain));
        $this->assertSame(hash('sha256', $plain), $token->token_hash);
        $this->assertArrayNotHasKey('token_hash', $token->toArray());

        $token->revoke();
        $token->revoke();

        $entries = AuditEntry::query()->where('auditable_type', $token->getMorphClass())->orderBy('id')->get();
        $this->assertSame(['created', 'revoked'], $entries->pluck('event')->all());
        foreach ($entries as $entry) {
            $encoded = json_encode([$entry->old_values, $entry->new_values]);
            $this->assertStringNotContainsString($plain, $encoded);
            $this->assertStringNotContainsString($token->token_hash, $encoded);
        }
    }

    public function test_last_used_is_written_at_most_once_a_minute(): void
    {
        $token = GestionIaToken::factory()->create();
        $this->travelTo(now()->startOfMinute());

        $token->touchUsed();
        $first = $token->refresh()->last_used_at;
        $this->travel(30)->seconds();
        $token->touchUsed();
        $this->assertTrue($first->equalTo($token->refresh()->last_used_at));

        $this->travel(31)->seconds();
        $token->touchUsed();
        $this->assertTrue($token->refresh()->last_used_at->gt($first));
    }

    public function test_keys_and_names_derive_from_each_other(): void
    {
        $this->assertSame('jefe-de-cobranza', ProjectRole::keyFromName('Jefe de cobranza'));
        $this->assertSame('gerente-cartera', ProjectRole::keyFromName('Gerente  Cartera'));
        $this->assertSame('Gerente cartera', ProjectRole::nameFromKey('gerente-cartera'));
    }

    public function test_the_app_history_names_roles_and_people_without_email(): void
    {
        $app = TrackedApp::factory()->create();
        $role = ProjectRole::factory()->for($app, 'app')->create(['name' => 'Gerente de cartera']);
        ProjectRoleMember::factory()->for($role, 'role')->create(['name' => 'Laura Méndez', 'email' => 'laura@example.test']);

        $entries = AuditTimeline::forApp($app, 1, true)['entries'];

        $this->assertSame('Agregó a una persona a un rol', $entries[0]['title']);
        $this->assertSame('Laura Méndez · Gerente de cartera', $entries[0]['excerpt']);
        $this->assertSame('Agregó un rol del proyecto', $entries[1]['title']);
        $this->assertStringNotContainsString('laura@example.test', json_encode($entries));
    }
}
