<?php

namespace Tests\Feature\Mail;

use App\Mail\Digest\DigestEmail;
use App\Mail\Digest\DigestWindow;
use App\Models\TrackedApp;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsAuditFixtures;
use Tests\TestCase;

/**
 * Moving one app in the priority list shifts the ranks of many others (one marked audit entry each).
 * The digest folds those shifts into one line per reorder instead of one block per shifted app.
 */
class DigestReorderEmailTest extends TestCase
{
    use BuildsAuditFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tracker.example.test']);
        $this->travelTo(CarbonImmutable::parse('2026-11-06 06:00:00', 'America/Bogota'));
    }

    private function email(): DigestEmail
    {
        return DigestEmail::build(DigestWindow::resolve(0), now());
    }

    private function person(string $name): User
    {
        return User::factory()->create(['name' => $name]);
    }

    private function metric(string $html, string $metric): string
    {
        $this->assertSame(1, preg_match('/data-metric="'.$metric.'"[^>]*>\s*(\d+)\s*</', $html, $match), $metric);

        return $match[1];
    }

    /**
     * Moves APP-01 from rank 8 to rank 1: the app's own entry (rank and tier, written by its observer)
     * and one marked shift entry for each of the next apps (APP-02, APP-03...).
     *
     * @return array<int, TrackedApp> the shifted apps, keyed 1..n
     */
    private function reorder(int $shifted = 8, string $at = '2026-11-05 10:15:20'): array
    {
        $actor = $this->person('Ana Pérez');
        $moved = $this->quietApp('APP-01', 'Movida');
        $this->audit($moved->id, 'updated', ['priority_rank' => 8, 'priority_tier' => 'mediano'], ['priority_rank' => 1, 'priority_tier' => 'inmediato'], $actor, $at);
        $apps = [];
        foreach ($shifted > 0 ? range(1, $shifted) : [] as $i) {
            $apps[$i] = $this->quietApp(sprintf('APP-%02d', $i + 1), 'Desplazada '.($i + 1));
            $this->audit($apps[$i]->id, 'updated', ['priority_rank' => $i], ['priority_rank' => $i + 1, 'shift' => true], $actor, $at);
        }

        return $apps;
    }

    public function test_shifted_ranks_collapse_into_one_reorder_line_instead_of_one_block_per_app(): void
    {
        $this->reorder();

        $html = $this->email()->html;

        $this->assertStringContainsString('Reordenamiento de prioridades', $html);
        $this->assertStringContainsString('05/11 10:15 · Ana Pérez · Reordenó prioridades: APP-02 #1→#2, APP-03 #2→#3', $html);
        $this->assertStringContainsString('APP-09 #8→#9', $html);
        // The shifted apps get no block of their own; the moved app keeps its normal one.
        $this->assertStringNotContainsString('APP-02 · Desplazada 2', $html);
        $this->assertStringContainsString('APP-01 · Movida', $html);
        $this->assertStringContainsString('Prioridad: #8 → #1', $html);
        $this->assertStringNotContainsString('shift', $html);
    }

    public function test_shifts_do_not_count_as_apps_with_changes_priority_changes_or_changes(): void
    {
        $this->reorder();

        $email = $this->email();

        $this->assertSame(['entries' => 1, 'new_apps' => 0, 'apps_changed' => 1, 'comments' => 0, 'priority_changes' => 1], $email->counts);
        $this->assertSame('1', $this->metric($email->html, 'apps_changed'));
        $this->assertSame('1', $this->metric($email->html, 'priority_changes'));
        $this->assertStringContainsString('· 1 cambio', $email->subject);
    }

    public function test_a_shifted_app_that_also_changed_for_real_still_counts_and_keeps_its_block(): void
    {
        $apps = $this->reorder(2);
        $this->audit($apps[1]->id, 'updated', ['progress' => 1], ['progress' => 9], null, '2026-11-05 12:00:00');

        $email = $this->email();

        $this->assertSame(2, $email->counts['apps_changed']);
        $this->assertStringContainsString('APP-02 · Desplazada 2', $email->html);
        $this->assertStringContainsString('Avance: 1% → 9%', $email->html);
        $this->assertStringNotContainsString('Prioridad: #1 → #2', $email->html);
    }

    public function test_a_reorder_lists_at_most_20_apps(): void
    {
        $this->reorder(0);
        $actor = $this->person('Luis Gómez');
        foreach (range(1, 25) as $i) {
            $app = $this->quietApp(sprintf('CLD-%02d', $i));
            $this->audit($app->id, 'updated', ['priority_rank' => $i], ['priority_rank' => $i + 1, 'shift' => true], $actor, '2026-11-05 11:00:00');
        }

        $html = $this->email()->html;

        $this->assertStringContainsString('CLD-20 #20→#21', $html);
        $this->assertStringNotContainsString('CLD-21 #21→#22', $html);
        $this->assertStringContainsString('y 5 más', $html);
    }

    public function test_reorders_by_different_people_or_minutes_are_separate_lines(): void
    {
        $this->reorder(1, '2026-11-05 10:15:20');
        $other = $this->person('Luis Gómez');
        $a = $this->quietApp('APP-20');
        $b = $this->quietApp('APP-21');
        $this->audit($a->id, 'updated', ['priority_rank' => 4], ['priority_rank' => 5, 'shift' => true], $other, '2026-11-05 10:15:40');
        $this->audit($b->id, 'updated', ['priority_rank' => 6], ['priority_rank' => 7, 'shift' => true], $other, '2026-11-05 10:16:05');

        $html = $this->email()->html;

        $this->assertSame(3, substr_count($html, 'Reordenó prioridades:'));
        $this->assertStringContainsString('Luis Gómez · Reordenó prioridades: APP-20 #4→#5', $html);
    }

    public function test_a_shift_of_a_deleted_app_does_not_break_the_reorder_line(): void
    {
        $actor = $this->person('Ana Pérez');
        $this->audit(777, 'updated', ['priority_rank' => 2], ['priority_rank' => 3, 'shift' => true], $actor, '2026-11-05 10:15:20');

        $this->assertStringContainsString('(app eliminada) #2→#3', $this->email()->html);
    }

    public function test_a_window_with_only_shifts_still_produces_an_honest_email(): void
    {
        $actor = $this->person('Ana Pérez');
        $app = $this->quietApp('APP-02');
        $this->audit($app->id, 'updated', ['priority_rank' => 2], ['priority_rank' => 3, 'shift' => true], $actor, '2026-11-05 10:15:20');

        $email = $this->email();

        $this->assertSame(0, $email->counts['entries']);
        $this->assertStringContainsString('Reordenó prioridades: APP-02 #2→#3', $email->html);
        $this->assertStringContainsString('· 0 cambios', $email->subject);
    }
}
