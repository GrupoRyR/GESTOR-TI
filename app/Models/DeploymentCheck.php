<?php

namespace App\Models;

use Database\Factories\DeploymentCheckFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One check of a delivery: a sentence a project role verifies («Funciona» / «No funciona»). G1 only creates them as
 * pending; the verification columns (who, when, reason, image, correction, reminders) are written from G2 on.
 *
 * `role_key` keeps the key the record named, so a check still says which role it was for when its role is deleted.
 */
class DeploymentCheck extends Model
{
    /** @use HasFactory<DeploymentCheckFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PASSED = 'passed';

    public const STATUS_FAILED = 'failed';

    public const MAX_TEXT = 500;

    /** The most checks one delivery can have. */
    public const MAX_PER_DEPLOYMENT = 100;

    protected $table = 'deployment_checks';

    protected $guarded = ['*'];

    protected $attributes = ['status' => self::STATUS_PENDING];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'reminded_at' => 'datetime',
            'escalated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'deployment_id');
    }

    /**
     * @return BelongsTo<ProjectRole, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(ProjectRole::class, 'project_role_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
