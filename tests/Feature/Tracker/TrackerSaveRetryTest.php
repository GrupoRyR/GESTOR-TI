<?php

namespace Tests\Feature\Tracker;

use App\Actions\SetAppPriority;
use App\Enums\PriorityTier;
use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Mockery\MockInterface;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * Deadlock handling of the save unit.
 *
 * RefreshDatabase wraps every test in a transaction, which would make the
 * controller's own transaction a nested one (Laravel never retries those). This
 * class migrates instead, so the controller's transaction is the outermost one,
 * as in production.
 */
class TrackerSaveRetryTest extends TestCase
{
    use DatabaseMigrations;
    use FakesViteManifest;
    use SignsInWithIdentity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();

        $company = Company::factory()->create(['slug' => 'segurex']);
        $this->signIn(User::factory()->for($company)->create(['role' => UserRole::Gerencia]), $company);
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function deadlock(): DeadlockException
    {
        return new DeadlockException('Deadlock found when trying to get lock; try restarting transaction');
    }

    public function test_a_deadlock_in_the_save_unit_is_retried_and_succeeds_on_the_second_attempt(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Gestor Cartera']);
        $real = new SetAppPriority;
        $calls = 0;
        $this->mock(SetAppPriority::class, function (MockInterface $mock) use ($real, &$calls) {
            $mock->shouldReceive('handle')->twice()->andReturnUsing(function (...$args) use ($real, &$calls) {
                if (++$calls === 1) {
                    throw $this->deadlock();
                }

                return $real->handle(...$args);
            });
        });

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['name' => 'Tras reintento', 'priority_rank' => '3', 'priority_tier' => 'corto']))
            ->assertRedirect(route('apps.show', $app));

        $fresh = $app->fresh();
        $this->assertSame(2, $calls);
        $this->assertSame('Tras reintento', $fresh->name);
        $this->assertSame(3, $fresh->priority_rank);
        $this->assertSame(PriorityTier::Corto, $fresh->priority_tier);

        // Only the successful attempt is on record: the first one was rolled back with its entries.
        $entries = AuditEntry::query()->where('app_id', $app->id)->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'updated'], $entries->pluck('event')->all());
        $this->assertSame(['name' => 'Tras reintento'], $entries[1]->new_values);
        $this->assertSame(['priority_rank' => 3, 'priority_tier' => 'corto'], $entries[2]->new_values);
    }

    public function test_the_retry_re_reads_the_locked_row_so_a_create_is_not_duplicated(): void
    {
        $calls = 0;
        $real = new SetAppPriority;
        $this->mock(SetAppPriority::class, function (MockInterface $mock) use ($real, &$calls) {
            $mock->shouldReceive('handle')->twice()->andReturnUsing(function (...$args) use ($real, &$calls) {
                if (++$calls === 1) {
                    throw $this->deadlock();
                }

                return $real->handle(...$args);
            });
        });

        $this->post(route('apps.store'), TrackerSaveTest::payload(['priority_rank' => '2']))->assertRedirect(route('apps.show', 'APP-90'));

        $this->assertSame(1, TrackedApp::query()->where('code', 'APP-90')->count());
        $app = TrackedApp::query()->where('code', 'APP-90')->sole();
        $this->assertSame(2, $app->priority_rank);
        $entries = AuditEntry::query()->where('app_id', $app->id)->orderBy('id')->get();
        $this->assertSame(['created', 'updated'], $entries->pluck('event')->all());
        $this->assertSame(2, $entries[1]->new_values['priority_rank']);
    }

    public function test_a_deadlock_that_keeps_happening_becomes_an_inline_error_and_saves_nothing(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Gestor Cartera']);
        $this->mock(SetAppPriority::class, fn (MockInterface $m) => $m->shouldReceive('handle')->times(3)->andThrow($this->deadlock()));

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['name' => 'No debe guardarse', 'priority_rank' => '3']))
            ->assertRedirect(route('apps.edit', $app));

        $this->assertSame('Gestor Cartera', $app->fresh()->name);
        $this->assertSame(['created'], AuditEntry::query()->where('app_id', $app->id)->pluck('event')->all());
        $this->get(route('apps.edit', $app))->assertOk()->assertSee('Inténtalo de nuevo')->assertSee('value="No debe guardarse"', false);
    }

    public function test_a_deadlock_while_creating_becomes_an_inline_error(): void
    {
        $this->mock(SetAppPriority::class, fn (MockInterface $m) => $m->shouldReceive('handle')->times(3)->andThrow($this->deadlock()));

        $this->post(route('apps.store'), TrackerSaveTest::payload(['priority_rank' => '3']))->assertRedirect(route('apps.create'));

        $this->assertDatabaseCount('apps', 0);
        $this->assertDatabaseCount('audit_log', 0);
        $this->get(route('apps.create'))->assertOk()->assertSee('Inténtalo de nuevo');
    }
}
