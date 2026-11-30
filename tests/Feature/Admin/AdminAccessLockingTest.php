<?php

namespace Tests\Feature\Admin;

use App\Actions\AdminAccess;
use App\Actions\AssignCompanyTenant;
use App\Actions\ChangeUserRole;
use App\Actions\UnlinkIdentity;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Identity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every read that decides "can any Admin still sign in" must be a LOCKING read taken after the company locks.
 * On MariaDB (REPEATABLE READ) a plain SELECT reads the snapshot of the transaction's first read, so two admins
 * demoting each other at once would both see the old state and both commit. SQLite cannot show snapshots and its
 * grammar omits `for update`, so the tests check the construction instead: the reads of the guard go through
 * AdminAccess::get(), the spy records the lock flag the builder has once it ran (null when `lockForUpdate()` is
 * missing), and no other SELECT on companies, users or identities runs inside the action's transaction.
 */
class AdminAccessLockingTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-4111-8111-111111111111';

    private SpyAdminAccess $spy;

    /** @var list<string> */
    private array $selects = [];

    private int $baseLevel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spy = new SpyAdminAccess;
        $this->app->instance(AdminAccess::class, $this->spy);
    }

    private function watch(): void
    {
        $this->baseLevel = DB::transactionLevel();
        $this->selects = [];
        DB::listen(function ($query) {
            if (DB::transactionLevel() > $this->baseLevel && preg_match('/^select .* from "(companies|users|identities)"/i', $query->sql) === 1) {
                $this->selects[] = $query->sql;
            }
        });
    }

    private function assertOnlyLockingReads(): void
    {
        $this->assertNotSame([], $this->spy->seen, 'The guard read nothing through AdminAccess.');
        foreach ($this->spy->seen as [$table, $lock]) {
            $this->assertTrue($lock === true, "A read of {$table} was not a locking read (lockForUpdate() missing).");
        }
        $this->assertCount(count($this->spy->seen), $this->selects, "Plain SELECTs ran next to the locking reads:\n".implode("\n", $this->selects));
        $this->assertSame('companies', $this->spy->seen[0][0], 'All companies are locked before anything else is read.');
    }

    /** @return array{Company, User, User, Identity} company, actor admin, other admin, the actor's session identity */
    private function scenario(): array
    {
        $company = Company::factory()->create(['tenant_id' => self::TENANT]);
        $actor = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $session = Identity::factory()->create(['user_id' => $actor->id, 'company_id' => $company->id, 'tenant_id' => self::TENANT]);
        Identity::factory()->create(['user_id' => $other->id, 'company_id' => $company->id, 'tenant_id' => self::TENANT]);

        return [$company, $actor, $other, $session];
    }

    public function test_the_admin_sign_in_check_reads_companies_admins_and_their_identities_with_locks(): void
    {
        $this->scenario();
        $this->watch();

        $this->assertTrue(DB::transaction(fn () => $this->spy->signableAdminExists()));

        $this->assertSame(['companies', 'users', 'identities'], array_column($this->spy->seen, 0));
        $this->assertOnlyLockingReads();
    }

    public function test_changing_a_role_reads_only_with_locks(): void
    {
        [, $actor, $other] = $this->scenario();
        $this->watch();

        app(ChangeUserRole::class)->handle($other, UserRole::Reader, $actor);

        $this->assertOnlyLockingReads();
    }

    public function test_changing_a_tenant_reads_only_with_locks(): void
    {
        [, , , $session] = $this->scenario();
        $derivados = Company::factory()->create();
        $this->watch();

        app(AssignCompanyTenant::class)->handle($derivados, '22222222-2222-4222-8222-222222222222', $session->id);

        $this->assertOnlyLockingReads();
    }

    public function test_unlinking_an_identity_reads_only_with_locks(): void
    {
        [$company, , , $session] = $this->scenario();
        $actor = User::query()->findOrFail($session->user_id);
        $reader = User::factory()->reader()->create();
        $target = Identity::factory()->create(['user_id' => $reader->id, 'company_id' => $company->id, 'tenant_id' => self::TENANT]);
        $this->watch();

        app(UnlinkIdentity::class)->handle($actor, $target->id, $session->id);

        $this->assertOnlyLockingReads();
    }

    public function test_the_check_after_the_write_is_a_second_set_of_locking_reads(): void
    {
        [, $actor, $other] = $this->scenario();
        $this->watch();

        app(ChangeUserRole::class)->handle($other, UserRole::Reader, $actor);

        // before and after the write: companies, users, identities each time.
        $tables = array_column($this->spy->seen, 0);
        $this->assertSame(2, count(array_keys($tables, 'identities', true)), 'The guard looked at the admin identities before and after the write.');
    }
}
