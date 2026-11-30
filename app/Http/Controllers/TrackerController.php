<?php

namespace App\Http\Controllers;

use App\Enums\AppStatus;
use App\Models\TrackedApp;
use App\Support\TrackerFilters;
use App\Support\TrackerStats;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class TrackerController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', TrackedApp::class);

        $filters = TrackerFilters::fromRequest($request);

        // Eager loading keeps the query count flat however many apps match.
        $apps = $filters->apply(TrackedApp::query())
            ->with(['ownerUser:id,name', 'overlaps:apps.id,apps.code'])
            ->byPriority()
            ->get();

        $stats = TrackerStats::forPortfolio();

        return view('tracker.index', [
            'filters' => $filters,
            'stats' => $stats,
            'apps' => $apps,
            'columns' => $this->boardColumns($apps),
        ]);
    }

    /**
     * Board columns in workflow order, each with its (possibly empty) apps.
     * Apps whose stored status is not an AppStatus go to a fifth column,
     * "Otro", that exists only while there is at least one such app.
     *
     * @param  Collection<int, TrackedApp>  $apps
     * @return Collection<int, array{key: string, label: string, apps: Collection<int, TrackedApp>}>
     */
    private function boardColumns(Collection $apps): Collection
    {
        $columns = collect(AppStatus::cases())->map(fn (AppStatus $status) => [
            'key' => $status->value,
            'label' => $status->label(),
            'apps' => $apps->filter(fn (TrackedApp $app) => $app->statusCase() === $status)->values(),
        ]);

        $unknown = $apps->filter(fn (TrackedApp $app) => $app->statusCase() === null)->values();

        return $unknown->isEmpty()
            ? $columns
            : $columns->push(['key' => 'otro', 'label' => 'Otro', 'apps' => $unknown]);
    }
}
