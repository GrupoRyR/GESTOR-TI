<?php

namespace App\Models;

use Database\Factories\AppRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A request («solicitud») or an improvement («mejora») filed from inside an app (Gestión IA G3, design §9).
 *
 * - Named outside the Tracker by `ref` only (`S-` + 10 random characters), never by its id.
 * - `status` is changed only by App\Support\GestionIa\RequestFlow, which checks the one transition table.
 * - The requester is the Microsoft account that filed it (`requester_tenant_id` + `requester_object_id`); the name and
 *   role are copies, kept for the screens after a person leaves a role. Names and e-mails never leave the Tracker.
 * - Texts are data: stored as written, always printed escaped, never followed as instructions.
 */
class AppRequest extends Model
{
    /** @use HasFactory<AppRequestFactory> */
    use HasFactory;

    public const KIND_IMPROVEMENT = 'mejora';

    public const KIND_REQUEST = 'solicitud';

    /** @var list<string> */
    public const KINDS = [self::KIND_IMPROVEMENT, self::KIND_REQUEST];

    public const STATUS_NEW = 'nueva';

    public const STATUS_TO_APPROVE = 'por_aprobar';

    public const STATUS_STUDY = 'en_estudio';

    public const STATUS_QUESTIONS = 'con_preguntas';

    public const STATUS_TO_AUTHORIZE = 'por_autorizar';

    public const STATUS_DEVELOPMENT = 'en_desarrollo';

    public const STATUS_DEPLOYED = 'desplegada';

    public const STATUS_VERIFIED = 'verificada';

    public const STATUS_REJECTED = 'rechazada';

    public const RISK_HIGH = 'alto';

    public const RISK_LOW = 'bajo';

    /**
     * The risk classes of design §9.1, by risk. The coordinator classifies; when in doubt, the risk is high.
     *
     * @var array<string, list<string>>
     */
    public const RISK_CLASSES = [
        self::RISK_HIGH => ['permisos', 'seguridad', 'datos_en_bloque', 'dinero', 'integraciones', 'secretos', 'otra_app', 'datos_personales'],
        self::RISK_LOW => ['pantallas', 'informes', 'campos_lectura', 'errores'],
    ];

    /** Who rejected: the area approver, the owner or the coordinator (through the bridge). */
    public const SIDE_APPROVER = 'aprobador';

    public const SIDE_OWNER = 'dueno';

    public const SIDE_COORDINATOR = 'coordinador';

    public const REF_PREFIX = 'S-';

    /** Crockford base32 (no I, L, O, U): 10 characters are 50 random bits. */
    public const REF_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const REF_PATTERN = '/^S-[0-9A-HJKMNP-TV-Z]{10}$/';

    /** The same pattern for a route constraint. */
    public const REF_ROUTE = 'S-[0-9A-HJKMNP-TV-Z]{10}';

    public const MAX_TITLE = 120;

    public const MAX_TEXT = 2000;

    public const MAX_REASON = 500;

    protected $table = 'app_requests';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'authorized_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public static function newRef(): string
    {
        $ref = self::REF_PREFIX;
        $last = strlen(self::REF_ALPHABET) - 1;

        for ($i = 0; $i < 10; $i++) {
            $ref .= self::REF_ALPHABET[random_int(0, $last)];
        }

        return $ref;
    }

    /** @return array<string, string> state => label, in the order of the flow */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_NEW => 'Nueva',
            self::STATUS_TO_APPROVE => 'Por aprobar',
            self::STATUS_STUDY => 'En estudio',
            self::STATUS_QUESTIONS => 'Con preguntas',
            self::STATUS_TO_AUTHORIZE => 'Por autorizar',
            self::STATUS_DEVELOPMENT => 'En desarrollo',
            self::STATUS_DEPLOYED => 'Desplegada',
            self::STATUS_VERIFIED => 'Verificada',
            self::STATUS_REJECTED => 'Rechazada',
        ];
    }

    public function statusLabel(): string
    {
        return self::statusLabels()[$this->status] ?? (string) $this->status;
    }

    /** The pill tone of the state: `warn` while it waits on a person, `good` verified, `crit` rejected. */
    public function statusTone(): string
    {
        return match ($this->status) {
            self::STATUS_TO_APPROVE, self::STATUS_QUESTIONS, self::STATUS_TO_AUTHORIZE => 'warn',
            self::STATUS_VERIFIED => 'good',
            self::STATUS_REJECTED => 'crit',
            default => '',
        };
    }

    public function riskClassLabel(): ?string
    {
        return $this->risk_class === null ? null : str_replace('_', ' ', (string) $this->risk_class);
    }

    public function isFiledBy(string $tenantId, string $objectId): bool
    {
        return $tenantId !== '' && $objectId !== ''
            && hash_equals((string) $this->requester_tenant_id, $tenantId)
            && hash_equals((string) $this->requester_object_id, $objectId);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeFiledBy(Builder $query, string $tenantId, string $objectId): void
    {
        $query->where('requester_tenant_id', $tenantId)->where('requester_object_id', $objectId);
    }

    public function hasImage(): bool
    {
        return is_string($this->image_path) && $this->image_path !== '';
    }

    /**
     * @return BelongsTo<TrackedApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(TrackedApp::class, 'app_id');
    }

    /**
     * @return BelongsTo<ProjectRole, $this>
     */
    public function requesterRole(): BelongsTo
    {
        return $this->belongsTo(ProjectRole::class, 'requester_role_id');
    }

    /**
     * @return BelongsTo<DeploymentCheck, $this>
     */
    public function check(): BelongsTo
    {
        return $this->belongsTo(DeploymentCheck::class, 'deployment_check_id');
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'deployment_id');
    }

    /**
     * @return HasMany<AppRequestMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(AppRequestMessage::class, 'app_request_id')->orderBy('id');
    }
}
