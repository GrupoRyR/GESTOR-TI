<?php

namespace App\Models;

use App\Observers\AppModuleObserver;
use App\Support\Audit\Auditable;
use Database\Factories\AppModuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One module of an app (a part of it that a correction can be about, for example "Ventas" in Panel).
 *
 * Only the name is mass assignable; the app is assigned by the controller. `name_key` is derived from the name
 * by App\Observers\AppModuleObserver on every save and carries the "unique per app, any case" index. Every
 * change goes through the model so the observer records it in the audit log.
 */
#[Fillable(['name'])]
#[ObservedBy(AppModuleObserver::class)]
class AppModule extends Model
{
    use Auditable;

    /** @use HasFactory<AppModuleFactory> */
    use HasFactory;

    /** Longest module name, in characters. */
    public const MAX_NAME = 80;

    /** The most modules one app can have, so the catalog and the correction form stay small. */
    public const MAX_PER_APP = 50;

    protected $table = 'app_modules';

    /**
     * The comparison form of a name: lower case, so "Ventas" and "ventas" are the same module.
     */
    public static function keyFor(string $name): string
    {
        return mb_strtolower($name);
    }

    /**
     * @return BelongsTo<TrackedApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(TrackedApp::class, 'app_id');
    }

    /**
     * @return HasMany<Correction, $this>
     */
    public function corrections(): HasMany
    {
        return $this->hasMany(Correction::class, 'module_id');
    }
}
