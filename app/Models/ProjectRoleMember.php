<?php

namespace App\Models;

use App\Support\Audit\Auditable;
use App\Support\Audit\AuditRecorder;
use Database\Factories\ProjectRoleMemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person in a project role (Gestión IA): a name and the Microsoft e-mail they sign in with.
 *
 * - The e-mail is stored trimmed and lowercased, so one person cannot be added twice to a role with another spelling.
 * - The audit log of the app records who was added or removed by NAME only: the app history is readable by every role
 *   that can open the app, and the e-mails of the people stay on the admin screen.
 */
#[Fillable(['name', 'email'])]
class ProjectRoleMember extends Model
{
    use Auditable;

    /** @use HasFactory<ProjectRoleMemberFactory> */
    use HasFactory;

    public const MAX_NAME = 80;

    public const MAX_EMAIL = 190;

    /** The most people one role can have. */
    public const MAX_PER_ROLE = 50;

    protected $table = 'project_role_members';

    protected static function booted(): void
    {
        static::created(fn (self $member) => $member->audit('created', [], $member->auditValues()));
        static::deleted(fn (self $member) => $member->audit('deleted', $member->auditValues(), []));
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** @return Attribute<string, string> */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => self::normalizeEmail($value));
    }

    /**
     * @return BelongsTo<ProjectRole, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(ProjectRole::class, 'project_role_id');
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function audit(string $event, array $old, array $new): void
    {
        $role = $this->role()->first();
        AuditRecorder::record($this, $role === null ? null : (int) $role->app_id, $event, $old, $new);
    }

    /** @return array<string, mixed> */
    private function auditValues(): array
    {
        return ['member' => $this->name, 'role' => $this->role()->value('name')];
    }
}
