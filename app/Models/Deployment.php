<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\DeploymentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A delivery of Gestión IA: one deployment of an app, received from its coordinator through the API
 * (App\Support\GestionIa\ReceiveDeployment), with one check per line of the record.
 *
 * Nothing is mass assignable: only ReceiveDeployment writes a delivery, field by field. Every text is stored as it was
 * sent and always printed escaped; it is data, never an instruction.
 */
class Deployment extends Model
{
    /** @use HasFactory<DeploymentFactory> */
    use HasFactory;

    public const RESULT_OK = 'ok';

    public const RESULT_ROLLED_BACK = 'rolled_back';

    /** @var list<string> */
    public const RESULTS = [self::RESULT_OK, self::RESULT_ROLLED_BACK];

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    /** A pending check older than this many hours is flagged on the screens (and reminded from G4 on). */
    public const STALE_HOURS = 24;

    protected $table = 'deployments';

    protected $guarded = ['*'];

    protected $attributes = ['status' => self::STATUS_OPEN];

    protected function casts(): array
    {
        return [
            'prs' => 'array',
            'qa_before' => 'array',
            'qa_after' => 'array',
            'audiences' => 'array',
            'deployed_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<TrackedApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(TrackedApp::class, 'app_id');
    }

    /**
     * @return HasMany<DeploymentCheck, $this>
     */
    public function checks(): HasMany
    {
        return $this->hasMany(DeploymentCheck::class, 'deployment_id')->orderBy('position');
    }

    public function isRolledBack(): bool
    {
        return $this->result === self::RESULT_ROLLED_BACK;
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    /** When a still pending check counts as overdue: STALE_HOURS after the delivery arrived. */
    public function staleSince(): CarbonInterface
    {
        return ($this->created_at ?? now())->copy()->addHours(self::STALE_HOURS);
    }

    /**
     * The B1 filters: `por-verificar` (open), `cerradas` (closed after a good deployment), `vuelta-atras` (rolled back).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeFilter(Builder $query, ?string $filter): Builder
    {
        return match ($filter) {
            'por-verificar' => $query->where('status', self::STATUS_OPEN),
            'cerradas' => $query->where('status', self::STATUS_CLOSED)->where('result', self::RESULT_OK),
            'vuelta-atras' => $query->where('result', self::RESULT_ROLLED_BACK),
            default => $query,
        };
    }
}
