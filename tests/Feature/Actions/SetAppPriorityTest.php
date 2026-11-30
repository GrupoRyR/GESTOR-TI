<?php

namespace Tests\Feature\Actions;

use App\Actions\SetAppPriority;
use App\Enums\PriorityTier;
use App\Enums\UserRole;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SetAppPriorityTest extends TestCase
{
    use RefreshDatabase;

    private function gerencia(): User
    {
        return User::factory()->gerencia()->create();
    }

    private function setPriority(User $actor, TrackedApp $app, ?int $rank, ?PriorityTier $tier = null): TrackedApp
    {
        return app(SetAppPriority::class)->handle($actor, $app, $rank, $tier);
    }

    /** @return array<int, int|null> app id => rank */
    private function ranks(): array
    {
        return TrackedApp::query()->orderBy('id')->pluck('priority_rank', 'id')->all();
    }

    public function test_admin_sets_rank_and_tier(): void
    {
        $app = TrackedApp::factory()->create();

        $result = $this->setPriority(User::factory()->admin()->create(), $app, 2, PriorityTier::Inmediato);

        $this->assertSame(2, $result->priority_rank);
        $this->assertSame(2, $app->fresh()->priority_rank);
        $this->assertSame(PriorityTier::Inmediato, $app->fresh()->priority_tier);
    }

    public function test_gerencia_sets_rank_and_tier(): void
    {
        $app = TrackedApp::factory()->create();

        $result = $this->setPriority($this->gerencia(), $app, 3, PriorityTier::Corto);

        $this->assertSame(3, $result->priority_rank);
        $this->assertSame(PriorityTier::Corto, $result->priority_tier);
        $fresh = $app->fresh();
        $this->assertSame(3, $fresh->priority_rank);
        $this->assertSame(PriorityTier::Corto, $fresh->priority_tier);
    }

    #[DataProvider('everyoneButAdminAndGerencia')]
    public function test_unauthorized_actor_leaves_the_database_unchanged(UserRole $role): void
    {
        $app = TrackedApp::factory()->prioritized(4, PriorityTier::Inmediato)->create();
        $other = TrackedApp::factory()->prioritized(5)->create();
        $actor = User::factory()->create(['role' => $role]);

        try {
            $this->setPriority($actor, $app, 1, PriorityTier::Mediano);
            $this->fail('Expected an AuthorizationException.');
        } catch (AuthorizationException) {
            // expected
        }

        $this->assertSame(4, $app->fresh()->priority_rank);
        $this->assertSame(PriorityTier::Inmediato, $app->fresh()->priority_tier);
        $this->assertSame(5, $other->fresh()->priority_rank);
    }

    /** @return array<string, array{UserRole}> */
    public static function everyoneButAdminAndGerencia(): array
    {
        return [
            'owner' => [UserRole::Owner],
            'reader' => [UserRole::Reader],
        ];
    }

    #[DataProvider('invalidRanks')]
    public function test_rank_outside_one_to_twenty_is_rejected(int $rank): void
    {
        $app = TrackedApp::factory()->prioritized(2, PriorityTier::Corto)->create();

        try {
            $this->setPriority($this->gerencia(), $app, $rank, PriorityTier::Mediano);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('priority_rank', $e->errors());
        }

        $this->assertSame(2, $app->fresh()->priority_rank);
        $this->assertSame(PriorityTier::Corto, $app->fresh()->priority_tier);
    }

    /** @return array<string, array{int}> */
    public static function invalidRanks(): array
    {
        return ['zero' => [0], 'minus one' => [-1], 'twenty-one' => [21]];
    }

    public function test_the_boundary_ranks_one_and_twenty_are_accepted(): void
    {
        $first = TrackedApp::factory()->create();
        $last = TrackedApp::factory()->create();

        $this->setPriority($this->gerencia(), $first, 1);
        $this->setPriority($this->gerencia(), $last, 20);

        $this->assertSame(1, $first->fresh()->priority_rank);
        $this->assertSame(20, $last->fresh()->priority_rank);
    }

    public function test_taking_an_occupied_rank_shifts_the_ones_below_down_by_one(): void
    {
        $a = TrackedApp::factory()->prioritized(1)->create();
        $b = TrackedApp::factory()->prioritized(2)->create();
        $c = TrackedApp::factory()->prioritized(3)->create();
        $new = TrackedApp::factory()->create();

        $this->setPriority($this->gerencia(), $new, 2, PriorityTier::Inmediato);

        $this->assertSame(1, $a->fresh()->priority_rank);
        $this->assertSame(2, $new->fresh()->priority_rank);
        $this->assertSame(3, $b->fresh()->priority_rank);
        $this->assertSame(4, $c->fresh()->priority_rank);
    }

    public function test_the_shift_stops_at_the_first_free_rank(): void
    {
        $b = TrackedApp::factory()->prioritized(2)->create();
        $c = TrackedApp::factory()->prioritized(3)->create();
        $far = TrackedApp::factory()->prioritized(10)->create();
        $new = TrackedApp::factory()->create();

        $this->setPriority($this->gerencia(), $new, 2);

        $this->assertSame(3, $b->fresh()->priority_rank);
        $this->assertSame(4, $c->fresh()->priority_rank);
        $this->assertSame(10, $far->fresh()->priority_rank);
    }

    public function test_moving_an_already_ranked_app_up_shifts_only_the_apps_in_between(): void
    {
        $a = TrackedApp::factory()->prioritized(1)->create();
        $b = TrackedApp::factory()->prioritized(2)->create();
        $c = TrackedApp::factory()->prioritized(3)->create();
        $d = TrackedApp::factory()->prioritized(4)->create();

        $this->setPriority($this->gerencia(), $d, 2);

        $this->assertSame(1, $a->fresh()->priority_rank);
        $this->assertSame(2, $d->fresh()->priority_rank);
        $this->assertSame(3, $b->fresh()->priority_rank);
        $this->assertSame(4, $c->fresh()->priority_rank);
    }

    public function test_moving_an_already_ranked_app_down_pulls_the_apps_in_between_up_and_leaves_the_rest(): void
    {
        $a = TrackedApp::factory()->prioritized(1)->create();
        $b = TrackedApp::factory()->prioritized(2)->create();
        $c = TrackedApp::factory()->prioritized(3)->create();
        $d = TrackedApp::factory()->prioritized(4)->create();

        $this->setPriority($this->gerencia(), $a, 3);

        $this->assertSame(1, $b->fresh()->priority_rank);
        $this->assertSame(2, $c->fresh()->priority_rank);
        $this->assertSame(3, $a->fresh()->priority_rank);
        $this->assertSame(4, $d->fresh()->priority_rank);
    }

    public function test_setting_the_rank_it_already_has_changes_nothing(): void
    {
        $a = TrackedApp::factory()->prioritized(1)->create();
        $b = TrackedApp::factory()->prioritized(2)->create();

        $this->setPriority($this->gerencia(), $a, 1, PriorityTier::Corto);

        $this->assertSame(1, $a->fresh()->priority_rank);
        $this->assertSame(2, $b->fresh()->priority_rank);
        $this->assertSame(PriorityTier::Corto, $a->fresh()->priority_tier);
    }

    public function test_a_shift_that_would_push_an_app_beyond_twenty_is_rejected_and_rolled_back(): void
    {
        $apps = [];
        foreach (range(1, 20) as $rank) {
            $apps[$rank] = TrackedApp::factory()->prioritized($rank)->create();
        }
        $new = TrackedApp::factory()->create();
        $before = $this->ranks();

        try {
            $this->setPriority($this->gerencia(), $new, 1, PriorityTier::Inmediato);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('priority_rank', $e->errors());
        }

        $this->assertSame($before, $this->ranks());
        $this->assertNull($new->fresh()->priority_tier);
    }

    public function test_a_full_list_still_allows_reordering_inside_it(): void
    {
        foreach (range(1, 20) as $rank) {
            TrackedApp::factory()->prioritized($rank)->create();
        }
        $last = TrackedApp::query()->where('priority_rank', 20)->firstOrFail();

        $this->setPriority($this->gerencia(), $last, 1);

        $ranks = array_values($this->ranks());
        sort($ranks);
        $this->assertSame(range(1, 20), $ranks);
        $this->assertSame(1, $last->fresh()->priority_rank);
    }

    /** @return array<int, TrackedApp> keyed by their original rank, 1..20 */
    private function fullList(): array
    {
        $apps = [];
        foreach (range(1, 20) as $rank) {
            $apps[$rank] = TrackedApp::factory()->prioritized($rank)->create();
        }

        return $apps;
    }

    /** @return array<string, array{int, int}> */
    public static function downwardMoves(): array
    {
        return ['1 to 5' => [1, 5], '1 to 20' => [1, 20], '5 to 6' => [5, 6], '19 to 20' => [19, 20]];
    }

    #[DataProvider('downwardMoves')]
    public function test_a_downward_move_in_a_full_list_pulls_the_apps_in_between_up(int $from, int $to): void
    {
        $apps = $this->fullList();

        $this->setPriority($this->gerencia(), $apps[$from], $to);

        foreach (range(1, 20) as $original) {
            $expected = match (true) {
                $original === $from => $to,
                $original > $from && $original <= $to => $original - 1,
                default => $original,
            };
            $this->assertSame($expected, $apps[$original]->fresh()->priority_rank, "app originally at $original");
        }
    }

    public function test_an_unranked_app_inserted_into_a_full_list_is_rejected_and_rolled_back(): void
    {
        $apps = $this->fullList();
        $new = TrackedApp::factory()->create();
        $before = $this->ranks();

        try {
            $this->setPriority($this->gerencia(), $new, 5, PriorityTier::Corto);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('priority_rank', $e->errors());
        }

        $this->assertSame($before, $this->ranks());
        $this->assertNull($new->fresh()->priority_tier);
    }

    public function test_the_callers_model_is_current_after_the_call(): void
    {
        $a = TrackedApp::factory()->prioritized(1)->create();
        $b = TrackedApp::factory()->prioritized(2)->create();
        $stale = TrackedApp::find($a->id);
        $a->forceFill(['priority_rank' => null])->save();
        $a->forceFill(['priority_rank' => 3])->save();

        $returned = $this->setPriority($this->gerencia(), $stale, 2, PriorityTier::Corto);

        $this->assertSame($returned, $stale);
        $this->assertSame(2, $stale->priority_rank);
        $this->assertSame(PriorityTier::Corto, $stale->priority_tier);
        $this->assertSame(3, $b->fresh()->priority_rank);
        $this->assertFalse($stale->isDirty());
    }

    public function test_null_rank_clears_it_and_leaves_the_others_alone(): void
    {
        $a = TrackedApp::factory()->prioritized(1)->create();
        $b = TrackedApp::factory()->prioritized(2, PriorityTier::Corto)->create();
        $c = TrackedApp::factory()->prioritized(3)->create();

        $this->setPriority($this->gerencia(), $b, null, PriorityTier::Corto);

        $this->assertNull($b->fresh()->priority_rank);
        $this->assertSame(PriorityTier::Corto, $b->fresh()->priority_tier);
        $this->assertSame(1, $a->fresh()->priority_rank);
        $this->assertSame(3, $c->fresh()->priority_rank);
    }

    public function test_tier_is_set_independently_of_rank(): void
    {
        $app = TrackedApp::factory()->prioritized(7, PriorityTier::Mediano)->create();

        $this->setPriority($this->gerencia(), $app, 7, PriorityTier::Inmediato);
        $this->assertSame(7, $app->fresh()->priority_rank);
        $this->assertSame(PriorityTier::Inmediato, $app->fresh()->priority_tier);

        $this->setPriority($this->gerencia(), $app, 7, null);
        $this->assertSame(7, $app->fresh()->priority_rank);
        $this->assertNull($app->fresh()->priority_tier);
    }

    public function test_a_tier_without_a_rank_is_allowed(): void
    {
        $app = TrackedApp::factory()->create();

        $this->setPriority($this->gerencia(), $app, null, PriorityTier::Corto);

        $this->assertNull($app->fresh()->priority_rank);
        $this->assertSame(PriorityTier::Corto, $app->fresh()->priority_tier);
    }
}
