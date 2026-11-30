<?php

namespace App\Models;

use App\Observers\CorrectionObserver;
use App\Support\Audit\Auditable;
use Database\Factories\CorrectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * One correction of an app: something to fix, pending until someone marks it done.
 *
 * Only the text is mass assignable. The app, the status, the kind, the responsible and who did what are
 * assigned by trusted code (the controller), never from request input. Every change goes through the model so that
 * App\Observers\CorrectionObserver records it in the audit log.
 */
#[Fillable(['description'])]
#[ObservedBy(CorrectionObserver::class)]
class Correction extends Model
{
    use Auditable;

    /** @use HasFactory<CorrectionFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_DONE = 'done';

    /** Something to fix. */
    public const KIND_CORRECTION = 'correccion';

    /** Something new to add to the app. */
    public const KIND_NOVELTY = 'novedad';

    /** Every kind and its Spanish label, in the order the form offers them. */
    public const KINDS = [
        self::KIND_CORRECTION => 'Corrección',
        self::KIND_NOVELTY => 'Novedad',
    ];

    /** The stages of the kanban, in column order. `desplegada` is the only one that means status `done`. */
    public const STAGE_NOT_STARTED = 'sin_empezar';

    public const STAGE_STARTED = 'iniciada';

    public const STAGE_IN_REVIEW = 'en_revision';

    public const STAGE_DEPLOYED = 'desplegada';

    /** Every stage and its Spanish label. */
    public const STAGES = [
        self::STAGE_NOT_STARTED => 'Sin empezar',
        self::STAGE_STARTED => 'Iniciada',
        self::STAGE_IN_REVIEW => 'En revisión',
        self::STAGE_DEPLOYED => 'Desplegada',
    ];

    protected $table = 'app_corrections';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'stage' => self::STAGE_NOT_STARTED,
        'kind' => self::KIND_CORRECTION,
    ];

    /**
     * `stage` and `status` never disagree: done is always desplegada and desplegada is always done. The Panel API and
     * old code only know the status, so a save that changes it (or sets a stage that contradicts it) is corrected here.
     */
    protected static function booted(): void
    {
        static::saving(function (Correction $correction): void {
            if ($correction->getAttribute('status') === self::STATUS_DONE) {
                $correction->setAttribute('stage', self::STAGE_DEPLOYED);
            } elseif ($correction->getAttribute('stage') === self::STAGE_DEPLOYED) {
                $correction->setAttribute('stage', self::STAGE_IN_REVIEW);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
            'delivery_date' => 'date',
            'deployed_date' => 'date',
        ];
    }

    /** The Spanish label of a kind; a value outside the list (not expected) is shown as it is. */
    public static function kindLabel(?string $kind): string
    {
        return self::KINDS[$kind ?? self::KIND_CORRECTION] ?? (string) $kind;
    }

    /** The Spanish label of a stage; a value outside the list (not expected) is shown as it is. */
    public static function stageLabel(?string $stage): string
    {
        return self::STAGES[$stage ?? self::STAGE_NOT_STARTED] ?? (string) $stage;
    }

    /** The status every stage means: only desplegada is done. */
    public static function statusForStage(string $stage): string
    {
        return $stage === self::STAGE_DEPLOYED ? self::STATUS_DONE : self::STATUS_PENDING;
    }

    /** Whether the delivery date has passed and the correction is not deployed yet. Today is not overdue. */
    public function isOverdue(): bool
    {
        $due = $this->getAttribute('delivery_date');

        return $due !== null && ! $this->isDone() && $due->lt(today());
    }

    /** The delivery date is set by the item's assignee (the user whose name is the responsible, any case) or an admin. */
    public function deliveryDateEditableBy(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        $assignee = $this->getAttribute('assignee_name');

        return is_string($assignee) && $assignee !== '' && Person::keyFor($assignee) === Person::keyFor((string) $user->name);
    }

    /** The deployment date is set by admins only. */
    public function deploymentDateEditableBy(?User $user): bool
    {
        return $user?->isAdmin() ?? false;
    }

    /**
     * Moves the correction to a stage of the kanban. Into desplegada it completes it (the deployment date is filled with
     * today when empty); out of desplegada it reopens it into that stage and clears the deployment date. Between the
     * pending stages only the stage changes. Saves through the model, so the audit log records it.
     */
    public function moveToStage(string $stage, ?User $by): void
    {
        if (! isset(self::STAGES[$stage])) {
            throw new InvalidArgumentException('Unknown stage.');
        }

        if ($stage === self::STAGE_DEPLOYED) {
            if (! $this->isDone()) {
                if ($this->getAttribute('deployed_date') === null) {
                    $this->deployed_date = today();
                }
                $this->complete($by);
            }

            return;
        }

        if ($this->isDone()) {
            $this->reopen($stage);

            return;
        }

        $this->stage = $stage;
        $this->save();
    }

    public function isNovelty(): bool
    {
        return $this->getAttribute('kind') === self::KIND_NOVELTY;
    }

    /**
     * Changes the responsible (null = nobody). Saves through the model, so the audit log records it.
     */
    public function assignTo(?string $name): void
    {
        $this->assignee_name = $name;
        $this->save();
    }

    /** Whether the correction has a picture. The columns are set only by App\Support\Corrections\CorrectionImageStore. */
    public function hasImage(): bool
    {
        $path = $this->getAttribute('image_path');

        return is_string($path) && $path !== '';
    }

    public function isDone(): bool
    {
        return $this->getAttribute('status') === self::STATUS_DONE;
    }

    /**
     * Marks it done by this user, now (null = a machine caller such as the API, which has no user and gives the
     * evidence `$note` instead). Saves through the model, so the audit log records it.
     */
    public function complete(?User $by, ?string $note = null): void
    {
        $this->status = self::STATUS_DONE;
        $this->stage = self::STAGE_DEPLOYED;
        $this->completed_by_user_id = $by?->getKey();
        $this->completed_at = now();
        if ($note !== null) {
            $this->completion_note = $note;
        }
        $this->save();
    }

    /**
     * Back to pending, into a pending stage (en revisión unless told otherwise): who completed it, when, the evidence
     * note and the deployment date are cleared (the audit log keeps the history).
     */
    public function reopen(string $stage = self::STAGE_IN_REVIEW): void
    {
        $this->status = self::STATUS_PENDING;
        $this->stage = $stage;
        $this->deployed_date = null;
        $this->completed_by_user_id = null;
        $this->completed_at = null;
        if ($this->getAttribute('completion_note') !== null) {
            $this->completion_note = null;
        }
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
     * The module the correction is about; null = the app as a whole (or the module was removed).
     *
     * @return BelongsTo<AppModule, $this>
     */
    public function module(): BelongsTo
    {
        return $this->belongsTo(AppModule::class, 'module_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }
}
