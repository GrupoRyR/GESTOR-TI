<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The column was nullable text with no constraint, so older data may hold '' (blank) where it means "no
        // tenant". NULL is the only "no tenant" the unique index tolerates more than once.
        DB::table('companies')->where('tenant_id', '')->update(['tenant_id' => null]);

        // The comparison ignores case and surrounding spaces: MariaDB's collation would treat them as equal and
        // the index would fail with an unreadable error. Nothing is deleted or rewritten here; a person decides
        // which company keeps the tenant.
        $duplicates = DB::table('companies')
            ->whereNotNull('tenant_id')
            ->selectRaw('LOWER(TRIM(tenant_id)) as tenant, COUNT(*) as companies')
            ->groupByRaw('LOWER(TRIM(tenant_id))')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('tenant')
            ->pluck('tenant')
            ->all();

        if ($duplicates !== []) {
            throw new RuntimeException(
                'Cannot add the unique index on companies.tenant_id: these tenant ids belong to more than one company: '
                .implode(', ', $duplicates).'. Nothing was changed. Clear or reassign them (php artisan companies:set-tenant, '
                .'or the Empresas y tenants screen) so each tenant belongs to one company, then run the migration again.'
            );
        }

        // One Entra tenant belongs to at most one company: the admin screen and `companies:set-tenant`
        // check it, and this index closes the race between two admins saving the same tenant at once.
        // NULL (no tenant yet) is allowed any number of times in both MariaDB and SQLite.
        Schema::table('companies', function (Blueprint $table) {
            $table->unique('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropUnique(['tenant_id']);
        });
    }
};
