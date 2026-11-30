<?php

namespace App\Models;

use App\Support\Audit\Auditable;
use App\Support\Audit\AuditRecorder;
use Database\Factories\ProjectRoleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A role of a project (Gestión IA), for example «Gerente de cartera» of Gestor de Cartera. The checks of a deployment
 * name a role by its `key`; the people of the role verify them (from G2 on).
 *
 * - The app is assigned by trusted code, never mass assigned. `key` is unique inside the app.
 * - At most one role per app is the area approver: only makeApprover() and clearApprover() change `is_approver`.
 * - Every change is written to the audit log of the app (created, approver_set, approver_cleared, deleted), with the
 *   role's name and key only.
 */
#[Fillable(['key', 'name'])]
class ProjectRole extends Model
{
    use Auditable;

    /** @use HasFactory<ProjectRoleFactory> */
    use HasFactory;

    public const MAX_KEY = 60;

    public const MAX_NAME = 80;

    /** The most roles one app can have, so the screen and an API call stay small. */
    public const MAX_PER_APP = 30;

    /** A role key as a deployment record writes it: lower case letters, digits and single dashes. */
    public const KEY_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    protected $table = 'project_roles';

    protected $attributes = ['is_approver' => false];

    protected function casts(): array
    {
        return ['is_approver' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::created(fn (self $role) => AuditRecorder::record($role, (int) $role->app_id, 'created', [], $role->auditValues()));

        static::updated(function (self $role): void {
            if ($role->wasChanged('is_approver')) {
                AuditRecorder::record($role, (int) $role->app_id, $role->is_approver ? 'approver_set' : 'approver_cleared', [], $role->auditValues());
            }
        });

        static::deleted(fn (self $role) => AuditRecorder::record($role, (int) $role->app_id, 'deleted', $role->auditValues(), []));
    }

    /** The key a role name becomes when an admin creates it: «Jefe de cobranza» → `jefe-de-cobranza`. */
    public static function keyFromName(string $name): string
    {
        return Str::limit(Str::slug($name), self::MAX_KEY, '');
    }

    /** The name a role gets when a deployment names a key the app does not have yet: `gerente-cartera` → «Gerente cartera». */
    public static function nameFromKey(string $key): string
    {
        return Str::limit(Str::ucfirst(str_replace('-', ' ', $key)), self::MAX_NAME, '');
    }

    /**
     * Makes this role the area approver of its app and clears the mark on any other role of the app, in one transaction
     * with the app's roles locked, so two admins cannot leave two approvers.
     */
    public function makeApprover(): void
    {
        DB::transaction(function (): void {
            $roles = self::query()->where('app_id', $this->app_id)->lockForUpdate()->get();

            foreach ($roles as $other) {
                if ($other->is_approver && ! $other->is($this)) {
                    $other->is_approver = false;
                    $other->save();
                }
            }

            $this->is_approver = true;
            $this->save();
        });
    }

    public function clearApprover(): void
    {
        $this->is_approver = false;
        $this->save();
    }

    /**
     * @return BelongsTo<TrackedApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(TrackedApp::class, 'app_id');
    }

    /**
     * @return HasMany<ProjectRoleMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(ProjectRoleMember::class, 'project_role_id')->orderBy('name')->orderBy('id');
    }

    /** @return array<string, mixed> */
    private function auditValues(): array
    {
        return ['role' => $this->name, 'key' => $this->key, 'approver' => (bool) $this->is_approver];
    }
}
