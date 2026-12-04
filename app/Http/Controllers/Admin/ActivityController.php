<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminWriteRequest;
use App\Models\AuditEntry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The admin entries of the audit log (the ones that belong to no app), newest first, read only.
 *
 * The summary of a change prints only the whitelisted fields of FIELDS, so a password, a token or any field this class
 * does not know about is never shown even if one were ever stored in the payload; values are shortened, and the view
 * escapes everything.
 */
class ActivityController extends Controller
{
    /** Most entries shown. */
    private const LIMIT = 100;

    private const MAX_VALUE = 80;

    /** @var array<string, string> event => Spanish title */
    private const EVENTS = [
        'linked' => 'Vinculó una identidad',
        'rejected' => 'Rechazó una solicitud de identidad',
        'unlinked' => 'Desvinculó una identidad',
        'tenant_changed' => 'Cambió el tenant de una empresa',
        'user_created' => 'Creó un usuario',
        'role_changed' => 'Cambió el rol',
        'recipient_added' => 'Agregó un destinatario',
        'recipient_activated' => 'Activó un destinatario',
        'recipient_deactivated' => 'Desactivó un destinatario',
        'recipient_removed' => 'Quitó un destinatario',
        'setting_changed' => 'Cambió un ajuste',
        'outbox_retried' => 'Reintentó un correo',
        // G4b: the hub's bridge publishing the owner's to-dos and taking back the «Hecho» marks (counts only).
        'tasks_published' => 'El centro publicó los pendientes del dueño',
        'task_marks_taken' => 'El centro recogió marcas «Hecho»',
        // G6a: the hub's bridge publishing every office's progress (counts only).
        'projects_published' => 'El centro publicó el avance de los proyectos',
    ];

    /** @var array<string, array<string, string>> short class name => event => Spanish title, for events whose name is generic */
    private const SUBJECT_EVENTS = [
        // G4b: the owner marked one of their to-dos «Hecho» from the Tracker.
        'GestionIaTask' => ['done' => 'Marcó «Hecho» un pendiente'],
    ];

    /** @var array<string, string> short class name => Spanish name */
    private const SUBJECTS = [
        'Identity' => 'Identidad',
        'IdentityRequest' => 'Solicitud de identidad',
        'Company' => 'Empresa',
        'User' => 'Usuario',
        'NotificationRecipient' => 'Destinatario',
        'Setting' => 'Ajuste',
        'OutboundEmail' => 'Correo en cola',
        'GestionIaToken' => 'Token de Gestión IA',
        'GestionIaTask' => 'Pendiente del dueño',
    ];

    /** @var array<string, string> channel => Spanish name */
    private const CHANNELS = ['web' => 'Web', 'console' => 'Consola', 'email' => 'Correo', 'api' => 'API'];

    /** @var array<string, string> the only payload fields ever shown, in display order: field => label */
    private const FIELDS = [
        'name' => 'Nombre',
        'email' => 'Correo',
        'role' => 'Rol',
        'tenant_id' => 'Tenant',
        'kind' => 'Aviso',
        'active' => 'Activo',
        'key' => 'Ajuste',
        'value' => 'Valor',
        'user_id' => 'Usuario n.º',
        'company_id' => 'Empresa n.º',
        'request_id' => 'Solicitud n.º',
        'object_id' => 'Objeto',
        'link_check' => 'Vínculo',
        'status' => 'Estado',
    ];

    public function index(AdminWriteRequest $request): View
    {
        Gate::authorize('administer');

        $entries = AuditEntry::query()
            ->whereNull('app_id')
            ->with('user:id,name')
            ->select(['id', 'auditable_type', 'auditable_id', 'user_id', 'event', 'channel', 'old_values', 'new_values', 'created_at'])
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();

        return view('admin.activity', [
            'entries' => $entries->map(fn (AuditEntry $entry) => [
                'id' => $entry->id,
                'at' => $entry->created_at?->timezone('America/Bogota')->format('d/m/Y H:i'),
                'actor' => $entry->user?->name ?? ($entry->channel === 'console' ? 'Consola' : 'Sistema'),
                'channel' => self::CHANNELS[$entry->channel] ?? 'Otro',
                'title' => self::SUBJECT_EVENTS[class_basename((string) $entry->auditable_type)][$entry->event] ?? self::EVENTS[$entry->event] ?? 'Evento: '.Str::limit((string) $entry->event, 40, '…'),
                'subject' => (self::SUBJECTS[class_basename((string) $entry->auditable_type)] ?? Str::limit(class_basename((string) $entry->auditable_type), 40, '…')).' #'.(int) $entry->auditable_id,
                'summary' => self::summary(is_array($entry->old_values) ? $entry->old_values : [], is_array($entry->new_values) ? $entry->new_values : []),
            ])->all(),
            'total' => AuditEntry::query()->whereNull('app_id')->count(),
            'limit' => self::LIMIT,
        ]);
    }

    /**
     * One line per whitelisted field present: "Rol: reader → gerencia", or just the value when it did not change or
     * there is only one side (a creation or a removal).
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return list<string>
     */
    private static function summary(array $old, array $new): array
    {
        $lines = [];

        foreach (self::FIELDS as $field => $label) {
            $inOld = array_key_exists($field, $old) && ! is_array($old[$field]);
            $inNew = array_key_exists($field, $new) && ! is_array($new[$field]);

            if (! $inOld && ! $inNew) {
                continue;
            }

            $before = $inOld ? self::format($old[$field]) : null;
            $after = $inNew ? self::format($new[$field]) : null;

            $lines[] = match (true) {
                $inOld && $inNew && $before !== $after => "{$label}: {$before} → {$after}",
                $inNew => "{$label}: {$after}",
                default => "{$label}: {$before}",
            };
        }

        return $lines;
    }

    private static function format(mixed $value): string
    {
        return match (true) {
            $value === null || $value === '' => 'vacío',
            is_bool($value) => $value ? 'Sí' : 'No',
            default => Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $value)), self::MAX_VALUE, '…'),
        };
    }
}
