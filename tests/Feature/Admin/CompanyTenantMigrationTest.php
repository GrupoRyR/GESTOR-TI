<?php

namespace Tests\Feature\Admin;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * The unique index on companies.tenant_id is added to a table that may already hold data: blank tenants
 * become NULL, duplicates stop the migration with a message, and nothing is deleted.
 */
class CompanyTenantMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-4111-8111-111111111111';

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_06_000001_admin_unique_company_tenant.php');
    }

    /** The table as it was before the migration: no unique index (RefreshDatabase rolls this back). */
    private function withoutIndex(): void
    {
        Schema::table('companies', fn ($table) => $table->dropUnique(['tenant_id']));
    }

    private function company(string $slug, ?string $tenant): void
    {
        DB::table('companies')->insert(['slug' => $slug, 'name' => $slug, 'legal_name' => $slug, 'tenant_id' => $tenant, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_index_exists_after_migrating(): void
    {
        $this->company('a', self::TENANT);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->company('b', self::TENANT);
    }

    public function test_blank_tenants_become_null_before_the_index_is_added(): void
    {
        $this->withoutIndex();
        $this->company('a', '');
        $this->company('b', '');
        $this->company('c', self::TENANT);

        $this->migration()->up();

        $this->assertSame(2, DB::table('companies')->whereNull('tenant_id')->count());
        $this->assertSame(self::TENANT, DB::table('companies')->where('slug', 'c')->value('tenant_id'));
        $this->assertSame(3, DB::table('companies')->count(), 'No row is deleted.');
    }

    public function test_duplicate_tenants_stop_the_migration_with_a_message_listing_them_and_change_nothing(): void
    {
        $this->withoutIndex();
        $this->company('a', self::TENANT);
        $this->company('b', strtoupper(self::TENANT));
        $this->company('c', '22222222-2222-4222-8222-222222222222');

        try {
            $this->migration()->up();
            $this->fail('Expected the migration to refuse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString(self::TENANT, $e->getMessage());
            $this->assertStringNotContainsString('22222222', $e->getMessage());
            $this->assertStringContainsString('companies:set-tenant', $e->getMessage());
        }

        $this->assertSame(3, DB::table('companies')->count());
        $this->assertSame(strtoupper(self::TENANT), DB::table('companies')->where('slug', 'b')->value('tenant_id'));
    }
}
