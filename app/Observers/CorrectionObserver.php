<?php

namespace App\Observers;

use App\Models\Correction;
use App\Support\Audit\AuditRecorder;
use App\Support\Corrections\CorrectionImageStore;

/**
 * Records every change of a correction in the audit log, under the app it belongs to, so the history
 * section of the detail page can show it. Runs inside the model's save and delete (see
 * App\Support\Audit\Auditable): if the audit row cannot be written the change is rolled back.
 *
 * Events: `created`, `completed`, `reopened`, `assigned` (the responsible changed; the old and the new name are
 * both kept), `image_added`, `image_replaced`, `image_removed` (the picture; every entry carries only an `image`
 * true/false, never the file name or its path) and `deleted`. The description is stored whole in every entry (a
 * deleted correction must still be readable in the history); the timeline shortens it for display. The kind and the
 * responsible are stored by name in every entry too. Only the status, the responsible and the picture can change
 * after creation, and the controller offers no edit of the text, the kind or the module.
 */
class CorrectionObserver
{
    public function created(Correction $correction): void
    {
        AuditRecorder::record($correction, (int) $correction->app_id, 'created', [], $this->values($correction));
    }

    public function updated(Correction $correction): void
    {
        // The picture was added, replaced or removed. Only its presence is recorded, never the file name or path.
        if ($correction->wasChanged('image_path')) {
            $had = $this->hasPath($correction->getOriginal('image_path'));
            $has = $this->hasPath($correction->getAttribute('image_path'));

            AuditRecorder::record(
                $correction,
                (int) $correction->app_id,
                ! $had ? 'image_added' : ($has ? 'image_replaced' : 'image_removed'),
                $this->values($correction, before: true),
                $this->values($correction),
            );

            return;
        }

        if ($correction->wasChanged('assignee_name') && ! $correction->wasChanged('status')) {
            AuditRecorder::record(
                $correction,
                (int) $correction->app_id,
                'assigned',
                $this->values($correction, before: true),
                $this->values($correction),
            );

            return;
        }

        if (! $correction->wasChanged('status')) {
            // A move between pending stages, or a date: one entry carrying the old and the new values.
            if ($correction->wasChanged(['stage', 'delivery_date', 'deployed_date'])) {
                AuditRecorder::record(
                    $correction,
                    (int) $correction->app_id,
                    $correction->wasChanged('stage') ? 'stage_changed' : 'dates_changed',
                    $this->values($correction, before: true),
                    $this->values($correction),
                );
            }

            return;
        }

        $event = $correction->isDone() ? 'completed' : 'reopened';
        $old = $correction->getOriginal('status');

        AuditRecorder::record($correction, (int) $correction->app_id, $event, ['status' => $old], $this->values($correction));
    }

    public function deleted(Correction $correction): void
    {
        AuditRecorder::record($correction, (int) $correction->app_id, 'deleted', $this->values($correction), []);

        // The picture goes with the correction, once the delete has committed (a rolled back delete keeps the file).
        app(CorrectionImageStore::class)->forgetAfterCommit($correction->getAttribute('image_path'));
    }

    /**
     * @return array<string, mixed>
     */
    private function values(Correction $correction, bool $before = false): array
    {
        // The "before" side of an `assigned` entry carries the responsible the correction had until this save.
        $assignee = $before ? $correction->getOriginal('assignee_name') : $correction->getAttribute('assignee_name');

        return [
            'correction_id' => $correction->getKey(),
            'status' => (string) $correction->getAttribute('status'),
            'description' => (string) $correction->description,
            // The module is stored by name too: a removed module must still be readable in the history.
            'module_id' => $correction->module_id === null ? null : (int) $correction->module_id,
            'module' => $correction->module_id === null ? null : $correction->module?->name,
            // The kind and the responsible are stored by name too, as they were when the entry was written.
            'kind' => (string) $correction->getAttribute('kind'),
            'assignee' => is_string($assignee) && $assignee !== '' ? $assignee : null,
            // Whether it had a picture, as a flag only: the file name and path stay out of the audit log.
            // The kanban stage and the two dates (Y-m-d or null), as they were on each side of the change.
            'stage' => (string) ($before ? $correction->getOriginal('stage') : $correction->getAttribute('stage')),
            'delivery_date' => $this->day($before ? $correction->getOriginal('delivery_date') : $correction->getAttribute('delivery_date')),
            'deployed_date' => $this->day($before ? $correction->getOriginal('deployed_date') : $correction->getAttribute('deployed_date')),
            'image' => $this->hasPath($before ? $correction->getOriginal('image_path') : $correction->getAttribute('image_path')),
        ];
    }

    private function day(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (is_string($value) && $value !== '' ? substr($value, 0, 10) : null);
    }

    private function hasPath(mixed $path): bool
    {
        return is_string($path) && $path !== '';
    }
}
