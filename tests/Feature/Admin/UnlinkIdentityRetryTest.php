<?php

namespace Tests\Feature\Admin;

use App\Actions\UnlinkIdentity;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Identity;
use App\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

/**
 * A deadlock while unlinking is retried. RefreshDatabase would wrap the test in a transaction and make the
 * action's own transaction a nested one, which Laravel never retries, so this class migrates instead (the same
 * reason TrackerSaveRetryTest does).
 */
class UnlinkIdentityRetryTest extends TestCase
{
    use DatabaseMigrations;

    private const TENANT = '11111111-1111-4111-8111-111111111111';

    /** @return array{User, Identity, Identity} actor, its session identity, the identity to remove */
    private function scenario(): array
    {
        $company = Company::factory()->create(['tenant_id' => self::TENANT]);
        $admin = User::factory()->admin()->create();
        $session = Identity::factory()->create(['user_id' => $admin->id, 'company_id' => $company->id, 'tenant_id' => self::TENANT]);
        $reader = User::factory()->reader()->create();
        $target = Identity::factory()->create(['user_id' => $reader->id, 'company_id' => $company->id, 'tenant_id' => self::TENANT]);

        return [$admin, $session, $target];
    }

    public function test_a_deadlock_is_retried_and_succeeds_on_the_second_attempt(): void
    {
        [$admin, $session, $target] = $this->scenario();
        $calls = 0;
        $armed = true;
        Identity::deleting(function () use (&$calls, &$armed) {
            if ($armed && ++$calls === 1) {
                throw new DeadlockException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        try {
            app(UnlinkIdentity::class)->handle($admin, $target->id, $session->id);
        } finally {
            $armed = false;
        }

        $this->assertSame(2, $calls);
        $this->assertDatabaseMissing('identities', ['id' => $target->id]);
        $this->assertSame(1, AuditEntry::query()->where('event', 'unlinked')->count(), 'The failed attempt left no audit entry.');
    }

    public function test_a_deadlock_that_keeps_happening_is_not_swallowed(): void
    {
        [$admin, $session, $target] = $this->scenario();
        $armed = true;
        Identity::deleting(function () use (&$armed) {
            if ($armed) {
                throw new DeadlockException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        try {
            $this->expectException(DeadlockException::class);
            app(UnlinkIdentity::class)->handle($admin, $target->id, $session->id);
        } finally {
            $armed = false;
        }
    }
}
