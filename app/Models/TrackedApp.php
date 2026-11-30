<?php

namespace App\Models;

use App\Enums\AppOrigin;
use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Observers\TrackedAppObserver;
use App\Support\Audit\Auditable;
use Database\Factories\TrackedAppFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * An app of the portfolio. Named TrackedApp (table `apps`) so it never
 * collides with the framework's `App` facade alias.
 */
/*
 * `priority_rank`, `priority_tier` and `owner_user_id` are deliberately not
 * fillable: only Admin and Gerencia set the priority and ownership is assigned by the
 * app, so they are assigned explicitly (forceFill / property) by trusted code.
 */
#[Fillable([
    'code', 'name', 'company_scope', 'origin', 'status', 'progress', 'owner_name',
    'target_date', 'areas', 'description', 'next_step', 'expected_impact',
    'risk_governance', 'possible_duplicate',
])]
#[ObservedBy(TrackedAppObserver::class)]
class TrackedApp extends Model
{
    use Auditable;

    /** @use HasFactory<TrackedAppFactory> */
    use HasFactory;

    /**
     * The columns the audit log records, in the order the history shows them.
     * Anything not listed (ids, timestamps, and any future column) is never
     * written to the log: add a column here on purpose, and give it a label in
     * App\Support\Audit\AuditTimeline.
     *
     * @var list<string>
     */
    public const AUDITED_COLUMNS = [
        'code', 'name', 'status', 'progress', 'priority_rank', 'priority_tier', 'owner_name',
        'target_date', 'areas', 'description', 'next_step', 'expected_impact',
        'risk_governance', 'company_scope', 'origin', 'possible_duplicate', 'owner_user_id',
    ];

    protected $table = 'apps';

    /*
     * The column `pending_corrections` (one free text) is legacy: corrections are now rows of `app_corrections`
     * (see Correction). It stays in the table, unused, so a rollback of the release still works; it is neither
     * fillable nor audited, and the history keeps showing the old entries that mention it.
     */

    /**
     * The column defaults of the migration, so a new model (and the "created"
     * audit entry built from it) holds what the row will hold.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pendiente',
        'progress' => 0,
        'possible_duplicate' => false,
    ];

    /** Apps are addressed by their unique code (/apps/APP-05), never by the numeric id. */
    public function getRouteKeyName(): string
    {
        return 'code';
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'company_scope' => CompanyScope::class,
            'origin' => AppOrigin::class,
            'status' => AppStatus::class,
            'priority_tier' => PriorityTier::class,
            'progress' => 'integer',
            'priority_rank' => 'integer',
            'target_date' => 'date',
            'areas' => 'array',
            'possible_duplicate' => 'boolean',
        ];
    }

    /**
     * @param  Builder<TrackedApp>  $query
     */
    public function scopeInConstruction(Builder $query): void
    {
        $query->whereIn('status', array_map(fn (AppStatus $s) => $s->value, AppStatus::inConstruction()));
    }

    /**
     * @param  Builder<TrackedApp>  $query
     */
    public function scopeUnprioritized(Builder $query): void
    {
        $query->whereNull('priority_rank');
    }

    /**
     * Tracker order: ranked apps by rank, unranked apps last, then by code.
     *
     * @param  Builder<TrackedApp>  $query
     */
    public function scopeByPriority(Builder $query): void
    {
        $query->orderByRaw('priority_rank is null')->orderBy('priority_rank')->orderBy('code');
    }

    /*
     * Tolerant readers for the tracker page. The enum casts throw on a stored
     * value outside the enum, which would make the whole list answer 500 for
     * one odd row. These read the raw column, return the enum case when the
     * value is known and otherwise the raw text (always output with {{ }}).
     */
    public function statusCase(): ?AppStatus
    {
        return AppStatus::tryFrom($this->rawValue('status') ?? '');
    }

    public function statusLabel(): string
    {
        return $this->statusCase()?->label() ?? ($this->rawValue('status') ?? '');
    }

    public function originLabel(): string
    {
        return AppOrigin::tryFrom($this->rawValue('origin') ?? '')?->label() ?? ($this->rawValue('origin') ?? '');
    }

    public function companyLabel(): ?string
    {
        $raw = $this->rawValue('company_scope');

        return $raw === null ? null : (CompanyScope::tryFrom($raw)?->label() ?? $raw);
    }

    public function tierLabel(): ?string
    {
        $raw = $this->rawValue('priority_tier');

        return $raw === null ? null : (PriorityTier::tryFrom($raw)?->label() ?? $raw);
    }

    private function rawValue(string $column): ?string
    {
        $value = $this->attributes[$column] ?? null;

        return $value instanceof \BackedEnum ? (string) $value->value : ($value === null ? null : (string) $value);
    }

    /**
     * The stored text of an enum column when it is not a case of that enum
     * (legacy or hand-edited data); null when the column is empty or valid.
     */
    public function legacyValue(string $column): ?string
    {
        $enum = match ($column) {
            'status' => AppStatus::class,
            'origin' => AppOrigin::class,
            'company_scope' => CompanyScope::class,
            'priority_tier' => PriorityTier::class,
            default => null,
        };
        $raw = $this->rawValue($column);

        return ($enum === null || $raw === null || $raw === '' || $enum::tryFrom($raw) !== null) ? null : $raw;
    }

    /**
     * Shown as "Posible duplicado": the app has a recorded overlap, or the
     * inventory marked it by hand. Eager load `overlaps` before listing.
     */
    public function isFlaggedAsDuplicate(): bool
    {
        return $this->possible_duplicate || $this->overlaps->isNotEmpty();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function ownerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * @return HasMany<Comment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class, 'app_id');
    }

    /**
     * The corrections of this app, oldest first (the detail page lists pending ones before done ones).
     *
     * @return HasMany<Correction, $this>
     */
    public function corrections(): HasMany
    {
        return $this->hasMany(Correction::class, 'app_id')->orderBy('id');
    }

    /**
     * The Gestión IA deliveries of this app, newest first.
     *
     * @return HasMany<Deployment, $this>
     */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class, 'app_id')->orderByDesc('deployed_at')->orderByDesc('id');
    }

    /**
     * The Gestión IA roles of this app, in name order.
     *
     * @return HasMany<ProjectRole, $this>
     */
    public function projectRoles(): HasMany
    {
        return $this->hasMany(ProjectRole::class, 'app_id')->orderBy('name')->orderBy('id');
    }

    /**
     * The module catalog of this app, in alphabetical order.
     *
     * @return HasMany<AppModule, $this>
     */
    public function modules(): HasMany
    {
        return $this->hasMany(AppModule::class, 'app_id')->orderBy('name_key')->orderBy('id');
    }

    /**
     * Apps this one overlaps with. Each direction is stored as its own row.
     *
     * @return BelongsToMany<TrackedApp, $this>
     */
    public function overlaps(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'app_overlaps', 'app_id', 'overlaps_with_app_id')
            ->withPivot('note')
            ->withTimestamps();
    }

    /**
     * Record the overlap in both directions in one transaction.
     */
    public function markOverlap(self $other, ?string $note = null): void
    {
        if ($this->is($other)) {
            throw new InvalidArgumentException('An app cannot overlap with itself.');
        }

        DB::transaction(function () use ($other, $note) {
            $this->overlaps()->syncWithoutDetaching([$other->getKey() => ['note' => $note]]);
            $other->overlaps()->syncWithoutDetaching([$this->getKey() => ['note' => $note]]);
        });
    }
}
