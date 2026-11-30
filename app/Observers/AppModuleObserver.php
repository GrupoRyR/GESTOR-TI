<?php

namespace App\Observers;

use App\Models\AppModule;
use App\Support\Audit\AuditRecorder;

/**
 * Keeps the comparison key of a module in step with its name and records every change in the audit log,
 * under the app it belongs to, so the history section of the detail page shows it. Runs inside the model's
 * save and delete (see App\Support\Audit\Auditable): if the audit row cannot be written the change is rolled back.
 *
 * Events: `created`, `renamed` (the old and the new name are both kept) and `deleted`.
 */
class AppModuleObserver
{
    public function saving(AppModule $module): void
    {
        $module->name_key = AppModule::keyFor((string) $module->name);
    }

    public function created(AppModule $module): void
    {
        AuditRecorder::record($module, (int) $module->app_id, 'created', [], $this->values($module));
    }

    public function updated(AppModule $module): void
    {
        if (! $module->wasChanged('name')) {
            return;
        }

        AuditRecorder::record(
            $module,
            (int) $module->app_id,
            'renamed',
            ['module_id' => $module->getKey(), 'name' => (string) $module->getOriginal('name')],
            $this->values($module),
        );
    }

    public function deleted(AppModule $module): void
    {
        AuditRecorder::record($module, (int) $module->app_id, 'deleted', $this->values($module), []);
    }

    /**
     * @return array<string, mixed>
     */
    private function values(AppModule $module): array
    {
        return ['module_id' => $module->getKey(), 'name' => (string) $module->name];
    }
}
