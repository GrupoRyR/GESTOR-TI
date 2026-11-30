<?php

namespace App\Observers;

use App\Mail\NewApp\NewAppNotifier;
use App\Models\TrackedApp;
use App\Support\Audit\AuditedFields;
use App\Support\Audit\AuditRecorder;

/**
 * Records create, update and delete of an app in the audit log.
 *
 * Runs inside the model's save (see App\Support\Audit\Auditable), so an
 * exception here aborts and rolls back the change itself. Only the audited
 * columns (TrackedApp::AUDITED_COLUMNS) are ever written. A created app also queues the
 * "new app" e-mail (see NewAppNotifier); `withoutEvents` (the seeder) skips both.
 */
class TrackedAppObserver
{
    public function created(TrackedApp $app): void
    {
        AuditRecorder::record($app, $app->getKey(), 'created', [], AuditedFields::current($app));

        // Same transaction as the app: the outbox rows commit or roll back with it, and the sender
        // job is queued only after the commit. Updates and deletes send nothing.
        app(NewAppNotifier::class)->notify($app);
    }

    public function updated(TrackedApp $app): void
    {
        $changed = array_values(array_intersect(TrackedApp::AUDITED_COLUMNS, array_keys($app->getChanges())));
        if ($changed === []) {
            return; // only updated_at moved (or nothing audited)
        }

        $old = AuditedFields::original($app, $changed);
        $new = AuditedFields::current($app, $changed);

        // Normalising can make two raw spellings equal (a date with or without time).
        foreach ($changed as $column) {
            if ($old[$column] === $new[$column]) {
                unset($old[$column], $new[$column]);
            }
        }
        if ($new === []) {
            return;
        }

        AuditRecorder::record($app, $app->getKey(), 'updated', $old, $new);
    }

    public function deleted(TrackedApp $app): void
    {
        AuditRecorder::record($app, $app->getKey(), 'deleted', AuditedFields::original($app), []);
    }
}
