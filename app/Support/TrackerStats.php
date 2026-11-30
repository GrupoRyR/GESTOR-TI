<?php

namespace App\Support;

use App\Enums\AppStatus;
use App\Models\TrackedApp;

/**
 * Portfolio-wide numbers for the indicator tiles and the count line. They always describe every app,
 * never the filtered result, and come from a single aggregate query. Each status count is exactly what
 * the tile that carries it filters to (`status=...`), so the number and the list never disagree.
 */
final readonly class TrackerStats
{
    public function __construct(
        public int $total,
        public int $pending,
        /** Only "en desarrollo": the status filter of its tile does not include "en pruebas". */
        public int $development,
        public int $production,
        /** Whole percent over all apps, each progress clamped to 100 like the rows; 0 when there are none. */
        public int $averageProgress,
        public int $unprioritized,
    ) {}

    public static function forPortfolio(): self
    {
        $row = TrackedApp::query()->toBase()->selectRaw(
            'count(*) as total, '
            .'coalesce(sum(case when status = ? then 1 else 0 end), 0) as pending, '
            .'coalesce(sum(case when status = ? then 1 else 0 end), 0) as development, '
            .'coalesce(sum(case when status = ? then 1 else 0 end), 0) as production, '
            .'coalesce(avg(case when progress > 100 then 100 else progress end), 0) as average_progress, '
            .'coalesce(sum(case when priority_rank is null then 1 else 0 end), 0) as unprioritized',
            [AppStatus::Pendiente->value, AppStatus::EnDesarrollo->value, AppStatus::Produccion->value],
        )->first();

        return new self(
            total: (int) $row->total,
            pending: (int) $row->pending,
            development: (int) $row->development,
            production: (int) $row->production,
            averageProgress: (int) round((float) $row->average_progress),
            unprioritized: (int) $row->unprioritized,
        );
    }
}
