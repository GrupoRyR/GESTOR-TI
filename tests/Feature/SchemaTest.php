<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Identity;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function tables(): array
    {
        return [
            'companies' => ['companies', ['id', 'slug', 'name', 'legal_name', 'tenant_id', 'created_at', 'updated_at']],
            'users' => ['users', ['id', 'name', 'email', 'password', 'role', 'company_id']],
            'identities' => ['identities', ['id', 'user_id', 'company_id', 'tenant_id', 'object_id', 'email']],
            'identity_requests' => ['identity_requests', ['id', 'tenant_id', 'object_id', 'email', 'name', 'company_id', 'last_seen_at']],
            'apps' => ['apps', [
                'id', 'code', 'name', 'company_scope', 'origin', 'status', 'progress', 'owner_name',
                'owner_user_id', 'target_date', 'areas', 'description', 'next_step', 'pending_corrections',
                'expected_impact', 'risk_governance', 'priority_rank', 'priority_tier', 'possible_duplicate',
                'created_at', 'updated_at',
            ]],
            'app_overlaps' => ['app_overlaps', ['id', 'app_id', 'overlaps_with_app_id', 'note']],
            'app_corrections' => ['app_corrections', [
                'id', 'app_id', 'module_id', 'description', 'status', 'created_by_user_id', 'completed_by_user_id', 'completed_at', 'created_at', 'updated_at',
            ]],
            'app_modules' => ['app_modules', ['id', 'app_id', 'name', 'name_key', 'created_at', 'updated_at']],
            'comments' => ['comments', ['id', 'app_id', 'user_id', 'kind', 'body', 'source_message_id', 'created_at', 'updated_at']],
            'audit_log' => ['audit_log', [
                'id', 'auditable_type', 'auditable_id', 'app_id', 'user_id', 'event', 'channel', 'old_values', 'new_values', 'created_at',
            ]],
            'notification_recipients' => ['notification_recipients', ['id', 'user_id', 'email', 'kind', 'active']],
            'outbound_emails' => ['outbound_emails', [
                'id', 'kind', 'dedupe_key', 'recipient', 'subject', 'body_html', 'headers', 'status', 'attempts',
                'last_error', 'available_at', 'sent_at', 'created_at', 'updated_at',
            ]],
            'digest_runs' => ['digest_runs', ['id', 'from_audit_id', 'to_audit_id', 'entries_count', 'recipients_count', 'created_at', 'updated_at']],
            'inbound_messages' => ['inbound_messages', [
                'id', 'internet_message_id', 'graph_id', 'received_at', 'sender', 'subject', 'outcome', 'reason', 'comment_id', 'created_at', 'updated_at',
            ]],
            'sessions' => ['sessions', ['id', 'user_id', 'payload', 'last_activity']],
            'cache' => ['cache', ['key', 'value', 'expiration']],
            'jobs' => ['jobs', ['id', 'queue', 'payload', 'attempts']],
        ];
    }

    /**
     * @param  list<string>  $columns
     */
    #[DataProvider('tables')]
    public function test_table_exists_with_its_columns(string $table, array $columns): void
    {
        $this->assertTrue(Schema::hasTable($table), $table);
        $this->assertTrue(Schema::hasColumns($table, $columns), $table.' is missing a column');
    }

    public function test_audit_log_is_append_only_without_updated_at(): void
    {
        $this->assertFalse(Schema::hasColumn('audit_log', 'updated_at'));
    }

    public function test_users_password_is_nullable_and_role_defaults_to_reader(): void
    {
        $user = User::query()->forceCreate(['name' => 'No Password', 'email' => 'np@example.test'])->refresh();

        $this->assertNull($user->password);
        $this->assertSame('reader', $user->getRawOriginal('role'));
    }

    public function test_app_defaults(): void
    {
        $app = TrackedApp::query()->create(['code' => 'APP-99', 'name' => 'X', 'origin' => 'ti'])->refresh();

        $this->assertSame('pendiente', $app->getRawOriginal('status'));
        $this->assertSame(0, $app->progress);
        $this->assertFalse($app->possible_duplicate);
        $this->assertNull($app->priority_rank);
    }

    public function test_app_code_is_unique(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-01']);

        $this->expectException(QueryException::class);
        TrackedApp::factory()->create(['code' => 'APP-01']);
    }

    public function test_priority_rank_is_unique_but_null_is_repeatable(): void
    {
        TrackedApp::factory()->count(2)->create(['priority_rank' => null]);
        TrackedApp::factory()->create(['priority_rank' => 1]);

        $this->assertSame(3, TrackedApp::query()->count());

        $this->expectException(QueryException::class);
        TrackedApp::factory()->create(['priority_rank' => 1]);
    }

    public function test_company_slug_is_unique(): void
    {
        Company::factory()->create(['slug' => 'segurex']);

        $this->expectException(QueryException::class);
        Company::factory()->create(['slug' => 'segurex']);
    }

    public function test_identity_tenant_and_object_pair_is_unique(): void
    {
        Identity::factory()->create(['tenant_id' => 'tid-1', 'object_id' => 'oid-1']);
        Identity::factory()->create(['tenant_id' => 'tid-2', 'object_id' => 'oid-1']);

        $this->expectException(QueryException::class);
        Identity::factory()->create(['tenant_id' => 'tid-1', 'object_id' => 'oid-1']);
    }

    public function test_app_overlap_pair_is_unique(): void
    {
        [$a, $b] = TrackedApp::factory()->count(2)->create();
        $a->overlaps()->attach($b->id);

        $this->expectException(QueryException::class);
        $a->overlaps()->attach($b->id);
    }

    public function test_comment_source_message_id_is_unique_but_null_is_repeatable(): void
    {
        $app = TrackedApp::factory()->create();
        $app->comments()->create(['body' => 'a']);
        $app->comments()->create(['body' => 'b']);
        $app->comments()->create(['body' => 'c', 'source_message_id' => '<m1@example.test>']);

        $this->expectException(QueryException::class);
        $app->comments()->create(['body' => 'd', 'source_message_id' => '<m1@example.test>']);
    }

    public function test_comment_source_message_id_accepts_500_characters(): void
    {
        $id = '<'.str_repeat('a', 497).'>';
        $comment = TrackedApp::factory()->create()->comments()->create(['body' => 'x', 'source_message_id' => $id]);

        $this->assertSame($id, $comment->fresh()->source_message_id);
    }

    /**
     * SQLite does not report column lengths, so the declared length is read from
     * the migration: 500 chars * 4 bytes (utf8mb4) = 2000 fits MariaDB's 3072-byte index limit.
     */
    public function test_comment_source_message_id_is_declared_as_string_500(): void
    {
        $migration = file_get_contents(database_path('migrations/2026_11_04_000004_create_comments_table.php'));

        $this->assertStringContainsString("string('source_message_id', 500)->nullable()->unique()", $migration);
    }

    public function test_notification_recipient_email_and_kind_pair_is_unique(): void
    {
        NotificationRecipient::factory()->create(['email' => 'a@example.test', 'kind' => 'new_app']);
        NotificationRecipient::factory()->create(['email' => 'a@example.test', 'kind' => 'daily_digest']);

        $this->expectException(QueryException::class);
        NotificationRecipient::factory()->create(['email' => 'a@example.test', 'kind' => 'new_app']);
    }

    public function test_outbound_email_kind_key_and_recipient_triple_is_unique(): void
    {
        $attributes = ['kind' => 'new_app', 'dedupe_key' => 'app:1', 'recipient' => 'a@example.test'];
        OutboundEmail::factory()->create($attributes);
        OutboundEmail::factory()->create([...$attributes, 'recipient' => 'b@example.test']);
        OutboundEmail::factory()->create([...$attributes, 'kind' => 'daily_digest']);

        $this->expectException(QueryException::class);
        OutboundEmail::factory()->create($attributes);
    }

    public function test_outbound_email_defaults(): void
    {
        $id = DB::table('outbound_emails')->insertGetId([
            'kind' => 'new_app', 'dedupe_key' => 'app:9', 'recipient' => 'a@example.test',
            'subject' => 's', 'body_html' => '<p>x</p>',
        ]);

        $row = OutboundEmail::query()->findOrFail($id);
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertNull($row->available_at);
        $this->assertNull($row->sent_at);
    }

    /**
     * SQLite does not report column lengths, so the declared lengths are read from the migration:
     * (32 + 120 + 190) chars * 4 bytes (utf8mb4) = 1368 fits MariaDB's 3072-byte index limit.
     */
    public function test_outbound_email_unique_key_columns_are_bounded_in_the_migration(): void
    {
        $migration = file_get_contents(database_path('migrations/2026_11_05_000002_create_outbound_emails_table.php'));

        $this->assertStringContainsString("string('kind', 32)", $migration);
        $this->assertStringContainsString("string('dedupe_key', 120)", $migration);
        $this->assertStringContainsString("string('recipient', 190)", $migration);
        $this->assertStringContainsString("unique(['kind', 'dedupe_key', 'recipient'])", $migration);
        $this->assertStringContainsString("index(['status', 'available_at'])", $migration);
    }

    public function test_deleting_a_user_keeps_comments_and_nulls_the_author(): void
    {
        $user = User::factory()->create();
        $comment = TrackedApp::factory()->create()->comments()->create(['body' => 'x', 'user_id' => $user->id]);

        $user->delete();

        $this->assertNull($comment->fresh()->user_id);
    }

    public function test_deleting_a_user_cascades_identities_and_recipients(): void
    {
        $user = User::factory()->create();
        Identity::factory()->for($user)->create();
        NotificationRecipient::factory()->create(['user_id' => $user->id]);

        $user->delete();

        $this->assertSame(0, Identity::query()->count());
        $this->assertSame(0, NotificationRecipient::query()->count());
    }
}
