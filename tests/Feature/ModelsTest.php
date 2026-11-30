<?php

namespace Tests\Feature;

use App\Enums\AppOrigin;
use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\Company;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\NotificationRecipient;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class ModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_factory_creates_a_valid_row(): void
    {
        $this->assertModelExists(Company::factory()->create());
        $this->assertModelExists(User::factory()->create());
        $this->assertModelExists(Identity::factory()->create());
        $this->assertModelExists(TrackedApp::factory()->create());
        $this->assertModelExists(Comment::factory()->create());
        $this->assertModelExists(AuditEntry::factory()->create());
        $this->assertModelExists(NotificationRecipient::factory()->create());
    }

    public function test_app_factory_produces_unique_codes(): void
    {
        $codes = TrackedApp::factory()->count(30)->create()->pluck('code');

        $this->assertCount(30, $codes->unique());
    }

    public function test_app_enum_casts_round_trip(): void
    {
        $app = TrackedApp::factory()->create([
            'company_scope' => CompanyScope::Grupo,
            'origin' => AppOrigin::Claude,
            'status' => AppStatus::EnPruebas,
            'priority_tier' => PriorityTier::Corto,
        ])->fresh();

        $this->assertSame(CompanyScope::Grupo, $app->company_scope);
        $this->assertSame(AppOrigin::Claude, $app->origin);
        $this->assertSame(AppStatus::EnPruebas, $app->status);
        $this->assertSame(PriorityTier::Corto, $app->priority_tier);
    }

    public function test_app_json_and_date_casts_round_trip(): void
    {
        $app = TrackedApp::factory()->create([
            'areas' => ['Cartera', 'Ventas'],
            'target_date' => '2026-11-30',
        ])->fresh();

        $this->assertSame(['Cartera', 'Ventas'], $app->areas);
        $this->assertSame('2026-11-30', $app->target_date->toDateString());
    }

    public function test_user_role_cast_and_default(): void
    {
        $this->assertSame(UserRole::Reader, User::factory()->create()->fresh()->role);
        $this->assertSame(UserRole::Gerencia, User::factory()->create(['role' => UserRole::Gerencia])->fresh()->role);
    }

    public function test_mass_assignment_cannot_set_user_privilege_columns(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['role' => UserRole::Reader]);

        $user->fill(['name' => 'Renamed', 'role' => 'admin', 'company_id' => $company->id]);

        $this->assertSame('Renamed', $user->name);
        $this->assertSame(UserRole::Reader, $user->role);
        $this->assertNull($user->company_id);
    }

    public function test_mass_assignment_cannot_set_identity_request_ownership_columns(): void
    {
        $request = (new IdentityRequest)->fill([
            'tenant_id' => 'tid-evil',
            'object_id' => 'oid-evil',
            'company_id' => 1,
            'name' => 'A Name',
            'email' => 'a@example.test',
        ]);

        $this->assertNull($request->tenant_id);
        $this->assertNull($request->object_id);
        $this->assertNull($request->company_id);
        $this->assertSame('A Name', $request->name);
        $this->assertSame('a@example.test', $request->email);
    }

    public function test_identity_requests_are_unique_per_tenant_and_object(): void
    {
        IdentityRequest::factory()->create(['tenant_id' => 't1', 'object_id' => 'o1']);
        IdentityRequest::factory()->create(['tenant_id' => 't2', 'object_id' => 'o1']);

        $this->expectException(QueryException::class);
        IdentityRequest::factory()->create(['tenant_id' => 't1', 'object_id' => 'o1']);
    }

    public function test_mass_assignment_cannot_set_identity_ownership_columns(): void
    {
        $identity = (new Identity)->fill([
            'user_id' => 1,
            'company_id' => 1,
            'tenant_id' => 'tid-evil',
            'object_id' => 'oid-1',
            'email' => 'a@example.test',
        ]);

        $this->assertNull($identity->user_id);
        $this->assertNull($identity->company_id);
        $this->assertNull($identity->tenant_id);
        $this->assertSame('oid-1', $identity->object_id);
        $this->assertSame('a@example.test', $identity->email);
    }

    public function test_mass_assignment_cannot_set_app_priority_or_owner_user(): void
    {
        $app = (new TrackedApp)->fill([
            'code' => 'APP-99',
            'name' => 'X',
            'status' => AppStatus::EnPruebas,
            'priority_rank' => 1,
            'priority_tier' => PriorityTier::Inmediato,
            'owner_user_id' => 1,
        ]);

        $this->assertSame('APP-99', $app->code);
        $this->assertSame(AppStatus::EnPruebas, $app->status);
        $this->assertNull($app->priority_rank);
        $this->assertNull($app->priority_tier);
        $this->assertNull($app->owner_user_id);
    }

    public function test_privilege_columns_can_still_be_set_explicitly(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create();
        $user->forceFill(['role' => UserRole::Gerencia, 'company_id' => $company->id])->save();

        $app = TrackedApp::factory()->create();
        $app->priority_rank = 3;
        $app->priority_tier = PriorityTier::Corto;
        $app->owner_user_id = $user->id;
        $app->save();

        $this->assertSame(UserRole::Gerencia, $user->fresh()->role);
        $this->assertSame($company->id, $user->fresh()->company_id);
        $this->assertSame(3, $app->fresh()->priority_rank);
        $this->assertSame($user->id, $app->fresh()->owner_user_id);
    }

    public function test_user_has_identities_and_a_company(): void
    {
        $user = User::factory()->create();
        Identity::factory()->count(2)->for($user)->create();

        $this->assertCount(2, $user->identities);
        $this->assertNull($user->company);
    }

    public function test_identity_belongs_to_user_and_company(): void
    {
        $identity = Identity::factory()->create();

        $this->assertInstanceOf(User::class, $identity->user);
        $this->assertInstanceOf(Company::class, $identity->company);
    }

    public function test_scope_in_construction_returns_development_and_testing_only(): void
    {
        foreach (AppStatus::cases() as $status) {
            TrackedApp::factory()->create(['status' => $status]);
        }

        $statuses = TrackedApp::query()->inConstruction()->pluck('status')->all();

        $this->assertEqualsCanonicalizing([AppStatus::EnDesarrollo, AppStatus::EnPruebas], $statuses);
    }

    public function test_scope_unprioritized_returns_apps_without_rank(): void
    {
        TrackedApp::factory()->create(['priority_rank' => 1]);
        $loose = TrackedApp::factory()->create(['priority_rank' => null]);

        $this->assertSame([$loose->id], TrackedApp::query()->unprioritized()->pluck('id')->all());
    }

    public function test_mark_overlap_is_symmetric(): void
    {
        [$a, $b] = TrackedApp::factory()->count(2)->create();

        $a->markOverlap($b, 'Same scope');

        $this->assertSame([$b->id], $a->overlaps()->pluck('apps.id')->all());
        $this->assertSame([$a->id], $b->overlaps()->pluck('apps.id')->all());
        $this->assertSame('Same scope', $b->overlaps->first()->pivot->note);
    }

    public function test_mark_overlap_is_idempotent(): void
    {
        [$a, $b] = TrackedApp::factory()->count(2)->create();

        $a->markOverlap($b);
        $a->markOverlap($b, 'Updated note');
        $b->markOverlap($a);

        $this->assertSame(2, DB::table('app_overlaps')->count());
    }

    public function test_mark_overlap_refuses_self_overlap(): void
    {
        $a = TrackedApp::factory()->create();

        try {
            $a->markOverlap($a);
            $this->fail('Self-overlap must be refused.');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, DB::table('app_overlaps')->count());
        }
    }

    public function test_deleting_an_app_cascades_comments_and_overlaps_but_not_the_other_app(): void
    {
        [$a, $b] = TrackedApp::factory()->count(2)->create();
        $a->markOverlap($b);
        Comment::factory()->for($a, 'app')->count(2)->create();
        $keep = Comment::factory()->for($b, 'app')->create();

        $a->delete();

        $this->assertSame(0, Comment::query()->where('app_id', $a->id)->count());
        $this->assertSame(0, DB::table('app_overlaps')->count());
        $this->assertModelExists($b);
        $this->assertModelExists($keep);
    }

    public function test_comment_kind_defaults_to_comment_and_belongs_to_app_and_user(): void
    {
        $user = User::factory()->create();
        $app = TrackedApp::factory()->create();
        $comment = $app->comments()->create(['body' => 'Hello', 'user_id' => $user->id])->fresh();

        $this->assertSame('comment', $comment->kind);
        $this->assertTrue($comment->app->is($app));
        $this->assertTrue($comment->user->is($user));
    }

    public function test_audit_entry_stores_json_and_has_no_updated_at(): void
    {
        $entry = AuditEntry::factory()->create([
            'old_values' => ['status' => 'pendiente'],
            'new_values' => ['status' => 'produccion'],
        ])->fresh();

        $this->assertSame(['status' => 'pendiente'], $entry->old_values);
        $this->assertSame(['status' => 'produccion'], $entry->new_values);
        $this->assertNotNull($entry->created_at);
        $this->assertArrayNotHasKey('updated_at', $entry->getAttributes());
    }

    public function test_audit_entry_resolves_its_auditable(): void
    {
        $app = TrackedApp::factory()->create();
        $entry = AuditEntry::factory()->create([
            'auditable_type' => $app->getMorphClass(),
            'auditable_id' => $app->id,
        ]);

        $this->assertTrue($entry->auditable->is($app));
    }

    public function test_notification_recipient_active_defaults_to_true(): void
    {
        $recipient = NotificationRecipient::query()
            ->create(['email' => 'x@example.test', 'kind' => 'new_app'])->fresh();

        $this->assertTrue($recipient->active);
    }
}
