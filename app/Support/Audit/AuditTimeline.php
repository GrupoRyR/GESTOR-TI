<?php

namespace App\Support\Audit;

use App\Enums\AppOrigin;
use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Models\AppModule;
use App\Models\AppRequest;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\Correction;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\GestionIaToken;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Str;

/**
 * Turns the audit entries of one app into what the history section shows:
 * Spanish text, newest first, at most LIMIT entries, two queries however many
 * entries there are. The stored old and new values stay whole in the database;
 * long texts are shortened here only.
 *
 * Every string returned is plain text for `{{ }}`: nothing is HTML.
 */
final class AuditTimeline
{
    public const LIMIT = 50;

    /** Longest text shown for one value. */
    public const MAX_TEXT = 120;

    public const TIMEZONE = 'America/Bogota';

    /** @var array<string, string> */
    public const LABELS = [
        'code' => 'Código',
        'name' => 'Nombre',
        'status' => 'Estado',
        'progress' => 'Avance',
        'priority_rank' => 'Prioridad',
        'priority_tier' => 'Plazo',
        'owner_name' => 'Responsable',
        'target_date' => 'Fecha objetivo',
        'areas' => 'Áreas',
        'description' => 'Descripción',
        'next_step' => 'Siguiente paso',
        'pending_corrections' => 'Correcciones pendientes',
        'expected_impact' => 'Impacto esperado',
        'risk_governance' => 'Riesgo y gobernanza',
        'company_scope' => 'Empresa',
        'origin' => 'Origen',
        'possible_duplicate' => 'Posible duplicado',
        'owner_user_id' => 'Responsable (usuario)',
    ];

    private const EMPTY = 'vacío';

    /** Keys written next to the audited values that are never shown as a changed field. */
    public const MARKERS = ['shift'];

    /** Entries the detail page shows before the rest of the page folds into a disclosure. */
    public const VISIBLE = 5;

    /** Highest page number accepted from the query string; anything above is clamped to the last page anyway. */
    public const MAX_PAGE = 1000;

    /**
     * One page (LIMIT entries, newest first) of the history of an app: three queries however many
     * entries there are (the count, the page, the user names). A page past the last one is clamped
     * to the last, so the page is always bounded and never empty when there is history.
     *
     * @return array{entries: list<array{id: int, at: ?CarbonImmutable, actor: string, title: string, excerpt: ?string, changes: list<array{label: string, old: ?string, new: string}>}>, truncated: bool, page: int, pages: int, total: int}
     */
    /**
     * Gestión IA entries (deliveries, project roles and their people, tokens): shown in an app's history only to who may
     * open Gestión IA (Admin and Gerencia), since every other role gets 403 on those screens.
     *
     * @return list<string>
     */
    public static function gestionIaTypes(): array
    {
        return [
            (new Deployment)->getMorphClass(),
            (new DeploymentCheck)->getMorphClass(),
            (new ProjectRole)->getMorphClass(),
            (new ProjectRoleMember)->getMorphClass(),
            (new GestionIaToken)->getMorphClass(),
            (new AppRequest)->getMorphClass(),
        ];
    }

    public static function forApp(TrackedApp $app, int $page = 1, bool $withGestionIa = false): array
    {
        $scope = fn ($query) => $withGestionIa ? $query : $query->whereNotIn('auditable_type', self::gestionIaTypes());
        $total = $scope(AuditEntry::query()->where('app_id', $app->getKey()))->count();
        $pages = max(1, (int) ceil($total / self::LIMIT));
        $page = max(1, min($page, $pages));

        $rows = $scope(AuditEntry::query()
            ->with('user:id,name')
            ->where('app_id', $app->getKey()))
            ->orderByDesc('id')
            ->offset(($page - 1) * self::LIMIT)
            ->limit(self::LIMIT)
            ->get();

        $owners = self::ownerNames($rows->all());

        return [
            'entries' => $rows->map(fn (AuditEntry $entry) => self::describe($entry, $owners))->values()->all(),
            // Older entries exist beyond this page.
            'truncated' => $page < $pages,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ];
    }

    /**
     * The page number asked for in the query string: a whole number from 1 up; anything else is page 1.
     */
    public static function pageFrom(mixed $value): int
    {
        if (! is_string($value) && ! is_int($value)) {
            return 1;
        }

        $page = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_PAGE]]);

        return $page === false ? 1 : $page;
    }

    /**
     * Names for the user ids that appear as "Responsable (usuario)", in one query.
     *
     * @param  list<AuditEntry>  $entries
     * @return array<int, string>
     */
    public static function ownerNames(array $entries): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            foreach ([self::values($entry->old_values), self::values($entry->new_values)] as $values) {
                if (isset($values['owner_user_id']) && is_numeric($values['owner_user_id'])) {
                    $ids[(int) $values['owner_user_id']] = true;
                }
            }
        }

        return $ids === [] ? [] : User::query()->whereIn('id', array_keys($ids))->pluck('name', 'id')->all();
    }

    /**
     * Also used by the daily digest, so both word a change the same way.
     *
     * @param  array<int, string>  $owners  from ownerNames()
     * @return array{id: int, at: ?CarbonImmutable, actor: string, title: string, excerpt: ?string, changes: list<array{label: string, old: ?string, new: string}>}
     */
    public static function describe(AuditEntry $entry, array $owners): array
    {
        $old = self::values($entry->old_values);
        $new = self::values($entry->new_values);
        $isComment = $entry->auditable_type === (new Comment)->getMorphClass();

        $base = [
            'id' => $entry->id,
            'at' => $entry->created_at?->toImmutable()->timezone(self::TIMEZONE),
            'actor' => $entry->user?->name ?? $entry->getAttribute('actor_label') ?? 'Sistema',
            'excerpt' => null,
            'changes' => [],
        ];

        if ($isComment) {
            $body = $new['body'] ?? null;

            return array_merge($base, [
                'title' => 'Agregó un comentario',
                'excerpt' => is_string($body) && trim($body) !== '' ? self::shorten($body) : null,
            ]);
        }

        if ($entry->auditable_type === (new Correction)->getMorphClass()) {
            // The description is stored whole in the entry that created, completed, reopened or deleted it.
            $text = $new['description'] ?? $old['description'] ?? null;
            // The module the correction was about when the entry was written (entries from before modules have none).
            $module = $new['module'] ?? $old['module'] ?? null;
            if (is_string($text) && trim($text) !== '' && is_string($module) && trim($module) !== '') {
                $text = '['.$module.'] '.$text;
            }

            // Entries from before the kind existed are corrections. A novelty (something new to add) is worded as such.
            $novelty = ($new['kind'] ?? $old['kind'] ?? null) === Correction::KIND_NOVELTY;
            $noun = $novelty ? 'una novedad' : 'una corrección';
            $the = $novelty ? 'la novedad' : 'la corrección';

            // The responsible, by name as it was when the entry was written. An `assigned` entry shows the change.
            $changes = [];
            if ($entry->event === 'assigned') {
                $changes[] = [
                    'label' => 'Responsable',
                    'old' => self::person($old['assignee'] ?? null) ?? 'Sin responsable',
                    'new' => self::person($new['assignee'] ?? null) ?? 'Sin responsable',
                ];
            } elseif (($assignee = self::person($new['assignee'] ?? $old['assignee'] ?? null)) !== null) {
                $changes[] = ['label' => 'Responsable', 'old' => null, 'new' => $assignee];
            }

            // A stage move and a date change show the old and the new value.
            if ($entry->event === 'stage_changed') {
                $changes[] = [
                    'label' => 'Etapa',
                    'old' => Correction::stageLabel(is_string($old['stage'] ?? null) ? $old['stage'] : null),
                    'new' => Correction::stageLabel(is_string($new['stage'] ?? null) ? $new['stage'] : null),
                ];
            } elseif ($entry->event === 'dates_changed') {
                foreach (['delivery_date' => 'Fecha de entrega', 'deployed_date' => 'Fecha de despliegue'] as $key => $label) {
                    if (($old[$key] ?? null) !== ($new[$key] ?? null)) {
                        $changes[] = ['label' => $label, 'old' => self::day($old[$key] ?? null) ?? 'Sin fecha', 'new' => self::day($new[$key] ?? null) ?? 'Sin fecha'];
                    }
                }
            }
            // Completing or reopening also moves the stage and fills or clears the deployment date: say where it ended up.
            if (in_array($entry->event, ['completed', 'reopened'], true) && is_string($new['stage'] ?? null)) {
                $changes[] = ['label' => 'Etapa', 'old' => null, 'new' => Correction::stageLabel($new['stage'])];
                if (self::day($new['deployed_date'] ?? null) !== null) {
                    $changes[] = ['label' => 'Fecha de despliegue', 'old' => null, 'new' => self::day($new['deployed_date'])];
                }
            }
            $stageName = Correction::stageLabel(is_string($new['stage'] ?? null) ? $new['stage'] : null);

            return array_merge($base, [
                'title' => match ($entry->event) {
                    'created' => 'Agregó '.$noun,
                    'stage_changed' => 'Movió '.$noun.' a «'.$stageName.'»',
                    'dates_changed' => 'Cambió las fechas de '.$noun,
                    'completed' => 'Marcó '.$noun.' como completada',
                    'reopened' => 'Reabrió '.$noun,
                    'assigned' => 'Cambió el responsable de '.$noun,
                    'image_added' => 'Agregó una imagen a '.$the,
                    'image_replaced' => 'Cambió la imagen de '.$the,
                    'image_removed' => 'Quitó la imagen de '.$the,
                    'deleted' => 'Eliminó '.$noun,
                    default => 'Registró un cambio en '.$noun,
                },
                'excerpt' => is_string($text) && trim($text) !== '' ? self::shorten($text) : null,
                'changes' => $changes,
            ]);
        }

        if ($entry->auditable_type === (new AppModule)->getMorphClass()) {
            $name = $new['name'] ?? $old['name'] ?? null;
            $before = $entry->event === 'renamed' ? ($old['name'] ?? null) : null;
            $label = is_string($name) && trim($name) !== '' ? $name : null;

            return array_merge($base, [
                'title' => match ($entry->event) {
                    'created' => 'Agregó un módulo',
                    'renamed' => 'Renombró un módulo',
                    'deleted' => 'Eliminó un módulo',
                    default => 'Registró un cambio en un módulo',
                },
                // A rename shows both names; the others show the name. Shortened for display only.
                'excerpt' => $label === null ? null : self::shorten(is_string($before) && trim($before) !== '' ? $before.' → '.$label : $label),
            ]);
        }

        // Gestión IA: deliveries, project roles and their people, and API tokens. Names only (never e-mails or hashes).
        $gestionIa = self::describeGestionIa((string) $entry->auditable_type, (string) $entry->event, $old + $new);
        if ($gestionIa !== null) {
            return array_merge($base, $gestionIa);
        }

        return array_merge($base, match ($entry->event) {
            'created' => ['title' => 'Creó la aplicación', 'changes' => self::snapshot($new, $owners)],
            'deleted' => ['title' => 'Eliminó la aplicación', 'changes' => self::snapshot($old, $owners)],
            'updated' => ['title' => 'Modificó la aplicación', 'changes' => self::diff($old, $new, $owners)],
            default => ['title' => 'Registró un cambio'],
        });
    }

    /**
     * The title and excerpt of a Gestión IA entry, or null when the entry is of another kind.
     *
     * @param  array<string, mixed>  $values
     * @return array{title: string, excerpt: ?string}|null
     */
    private static function describeGestionIa(string $type, string $event, array $values): ?array
    {
        $text = fn (string $key): ?string => is_string($values[$key] ?? null) && trim($values[$key]) !== '' ? self::shorten($values[$key]) : null;

        return match ($type) {
            (new Deployment)->getMorphClass() => match ($event) {
                'closed' => ['title' => 'Cerró una entrega: todas sus pruebas verificadas', 'excerpt' => $text('version')],
                'reopened' => ['title' => 'Reabrió una entrega', 'excerpt' => $text('version')],
                default => [
                    'title' => ($values['result'] ?? null) === Deployment::RESULT_ROLLED_BACK ? 'Recibió una vuelta atrás' : 'Recibió una entrega para verificar',
                    'excerpt' => $text('version') === null ? $text('summary') : self::shorten($values['version'].' · '.($values['summary'] ?? '')),
                ],
            },
            (new DeploymentCheck)->getMorphClass() => [
                'title' => match ($event) {
                    'passed' => 'Verificó una prueba: funciona',
                    'failed' => 'Reportó una prueba que no funciona',
                    'reset' => 'Devolvió una prueba a pendiente',
                    default => 'Registró un cambio en una prueba',
                },
                'excerpt' => $text('reason') === null ? $text('check') : self::shorten($values['check'].' · '.$values['reason']),
            ],
            (new ProjectRole)->getMorphClass() => [
                'title' => match ($event) {
                    'created' => 'Agregó un rol del proyecto',
                    'approver_set' => 'Marcó un rol como aprobador',
                    'approver_cleared' => 'Quitó la marca de aprobador',
                    'deleted' => 'Eliminó un rol del proyecto',
                    default => 'Registró un cambio en un rol',
                },
                'excerpt' => $text('role'),
            ],
            (new ProjectRoleMember)->getMorphClass() => [
                'title' => $event === 'deleted' ? 'Quitó a una persona de un rol' : 'Agregó a una persona a un rol',
                'excerpt' => $text('member') === null ? null : self::shorten($values['member'].(is_string($values['role'] ?? null) ? ' · '.$values['role'] : '')),
            ],
            (new GestionIaToken)->getMorphClass() => [
                'title' => $event === 'revoked' ? 'Revocó un token de Gestión IA' : 'Creó un token de Gestión IA',
                'excerpt' => $text('token'),
            ],
            // G3: requests and improvements. The title is the requester's text (escaped where it is printed).
            (new AppRequest)->getMorphClass() => [
                'title' => match ($event) {
                    'filed' => ($values['kind'] ?? null) === AppRequest::KIND_IMPROVEMENT ? 'Recibió una propuesta de mejora' : 'Recibió una solicitud',
                    'moved' => 'Pasó una solicitud a «'.(AppRequest::statusLabels()[$values['status'] ?? ''] ?? 'otro estado').'»',
                    'asked' => 'El coordinador preguntó sobre una solicitud',
                    'answered' => 'Respondió las preguntas de una solicitud',
                    default => 'Registró un cambio en una solicitud',
                },
                'excerpt' => $text('title'),
            ],
            default => null,
        };
    }

    /** A stored Y-m-d day as d/m/Y, or null when there is none or it is not a day. */
    private static function day(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m)) {
            return null;
        }

        return $m[3].'/'.$m[2].'/'.$m[1];
    }

    /**
     * @return array<string, mixed>
     */
    private static function values(mixed $stored): array
    {
        return is_array($stored) ? $stored : [];
    }

    /**
     * The values a record had when it was created or deleted; empty ones are left out.
     *
     * @param  array<string, mixed>  $values
     * @param  array<int, string>  $owners
     * @return list<array{label: string, old: ?string, new: string}>
     */
    private static function snapshot(array $values, array $owners): array
    {
        $lines = [];
        foreach (self::labelled($values) as $column => $label) {
            if (self::isEmpty($values[$column] ?? null) || $values[$column] === false) {
                continue;
            }
            $lines[] = ['label' => $label, 'old' => null, 'new' => self::format($column, $values[$column], $owners)];
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<int, string>  $owners
     * @return list<array{label: string, old: ?string, new: string}>
     */
    private static function diff(array $old, array $new, array $owners): array
    {
        $lines = [];
        foreach (self::labelled($old, $new) as $column => $label) {
            if (! array_key_exists($column, $old) && ! array_key_exists($column, $new)) {
                continue;
            }
            $lines[] = [
                'label' => $label,
                'old' => self::format($column, $old[$column] ?? null, $owners),
                'new' => self::format($column, $new[$column] ?? null, $owners),
            ];
        }

        return $lines;
    }

    /**
     * The columns present in the given value sets with their label: the known ones in
     * display order, then any other string key (an audited column added without a
     * label) under its own name, so a change is never shown as an empty entry.
     *
     * @param  array<string, mixed>  ...$sets
     * @return array<string, string>
     */
    private static function labelled(array ...$sets): array
    {
        $present = [];
        foreach ($sets as $set) {
            foreach (array_keys($set) as $key) {
                if (is_string($key)) {
                    $present[$key] = true;
                }
            }
        }

        // Markers that describe the entry, not a field of the app (for example `shift`).
        $present = array_diff_key($present, array_flip(self::MARKERS));

        $labels = array_intersect_key(self::LABELS, $present);
        foreach (array_diff_key($present, self::LABELS) as $key => $_) {
            $labels[$key] = self::shorten($key);
        }

        return $labels;
    }

    private static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /**
     * @param  array<int, string>  $owners
     */
    private static function format(string $column, mixed $value, array $owners): string
    {
        if (self::isEmpty($value)) {
            return self::EMPTY;
        }

        // A value that is not a scalar or a list of scalars is never expected; show it as text.
        if (is_array($value) && $column !== 'areas') {
            return self::shorten((string) json_encode($value, JSON_UNESCAPED_UNICODE));
        }

        return match ($column) {
            'status' => self::enumLabel(AppStatus::class, $value),
            'origin' => self::enumLabel(AppOrigin::class, $value),
            'company_scope' => self::enumLabel(CompanyScope::class, $value),
            'priority_tier' => self::enumLabel(PriorityTier::class, $value),
            'progress' => is_numeric($value) ? (int) $value.'%' : self::shorten($value),
            'priority_rank' => is_numeric($value) ? '#'.(int) $value : self::shorten($value),
            'target_date' => self::date($value),
            'areas' => self::shorten(implode(', ', array_filter(array_map(
                fn ($area) => is_scalar($area) ? trim((string) $area) : '',
                is_array($value) ? $value : [$value],
            ), fn ($area) => $area !== ''))),
            'possible_duplicate' => in_array($value, [true, 1, '1', 'true'], true) ? 'Sí' : 'No',
            'owner_user_id' => is_numeric($value)
                ? ($owners[(int) $value] ?? 'Usuario #'.(int) $value)
                : self::shorten($value),
            default => self::shorten($value),
        };
    }

    /**
     * @param  class-string<\BackedEnum&object>  $enum
     */
    private static function enumLabel(string $enum, mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $case = $enum::tryFrom($text);

        // Legacy or hand-edited data keeps its raw text.
        return $case !== null && method_exists($case, 'label') ? $case->label() : self::shorten($text);
    }

    private static function date(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $date !== false && $date->format('Y-m-d') === $text ? $date->format('d/m/Y') : self::shorten($text);
    }

    /** A stored name as plain text, or null when there is none. */
    private static function person(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? self::shorten($value) : null;
    }

    /** One line, at most MAX_TEXT characters, with an ellipsis when cut. */
    private static function shorten(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';

        return Str::limit(trim((string) preg_replace('/\s+/u', ' ', $text)), self::MAX_TEXT, '…');
    }
}
