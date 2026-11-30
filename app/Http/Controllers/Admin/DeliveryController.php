<?php

namespace App\Http\Controllers\Admin;

use App\Actions\ChangeSetting;
use App\Actions\RetryOutboundEmail;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminWriteRequest;
use App\Http\Requests\Admin\UpdateDigestTimeRequest;
use App\Mail\Digest\DigestSchedule;
use App\Models\DigestRun;
use App\Models\OutboundEmail;
use App\Support\Settings;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Deliveries: the state of the outbox (read only), the effective mail configuration (yes/no and switches, never a
 * secret), the time of the daily digest (editable) and the retry of one failed row.
 *
 * Never selected, never shown: `body_html` and `headers` of a message. A reply tag in a subject or an error is masked.
 */
class DeliveryController extends Controller
{
    /** Most rows shown. */
    private const LIMIT = 50;

    /** Longest error shown. */
    private const MAX_ERROR = 140;

    private const MAX_SUBJECT = 120;

    /** The sender's own definition of "stuck": see FlushOutbox. */
    private const STUCK_AFTER_MINUTES = 30;

    /** Said next to the retry button and again in the confirmation: a row can fail after Graph accepted the message. */
    public const DUPLICATE_HINT = 'Comprueba antes si la persona ya recibió el correo: reintentar puede duplicarlo.';

    public const STATUSES = [
        OutboundEmail::STATUS_PENDING => 'Pendiente',
        OutboundEmail::STATUS_SENDING => 'Enviando',
        OutboundEmail::STATUS_SENT => 'Enviado',
        OutboundEmail::STATUS_FAILED => 'Fallido',
    ];

    /** @var array<string, string> */
    private const REFUSALS = [
        RetryOutboundEmail::ROW_GONE => 'Ese correo ya no existe.',
        RetryOutboundEmail::NOT_FAILED => 'Ese correo ya no está en estado fallido (otra persona lo reintentó o el envío cambió). No se hizo nada.',
        ChangeSetting::INVALID_VALUE => 'Escribe la hora como HH:MM en formato de 24 horas, por ejemplo 06:00 o 18:30.',
        ChangeSetting::CONFLICT => 'Otra persona cambió la hora al mismo tiempo. Revisa el valor actual e inténtalo de nuevo.',
    ];

    public function index(AdminWriteRequest $request): View
    {
        Gate::authorize('administer');

        $matrix = [];
        foreach (OutboundEmail::query()->selectRaw('status, kind, count(*) as total')->groupBy('status', 'kind')->get() as $group) {
            $matrix[$group->status][$group->kind] = (int) $group->total;
        }

        $rows = OutboundEmail::query()
            // Deliberately not `body_html` or `headers`.
            ->select(['id', 'kind', 'recipient', 'subject', 'status', 'attempts', 'available_at', 'sent_at', 'last_error'])
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();

        return view('admin.deliveries', [
            'statuses' => self::STATUSES,
            'duplicateHint' => self::DUPLICATE_HINT,
            'kinds' => RecipientController::KINDS,
            'matrix' => $matrix,
            'held' => OutboundEmail::query()->where('status', OutboundEmail::STATUS_PENDING)->whereNotNull('last_error')->count(),
            'stuck' => OutboundEmail::query()->where('status', OutboundEmail::STATUS_SENDING)->where('updated_at', '<', now()->subMinutes(self::STUCK_AFTER_MINUTES))->count(),
            'stuckMinutes' => self::STUCK_AFTER_MINUTES,
            'total' => OutboundEmail::query()->count(),
            'rows' => $rows,
            'subjects' => $rows->mapWithKeys(fn (OutboundEmail $row) => [$row->id => Str::limit(self::mask((string) $row->subject), self::MAX_SUBJECT, '…')]),
            'rowErrors' => $rows->mapWithKeys(fn (OutboundEmail $row) => [$row->id => $row->last_error === null ? null : Str::limit(self::mask($row->last_error), self::MAX_ERROR, '…')]),
            'config' => self::configuration(),
            'digestTime' => DigestSchedule::effectiveTime(),
            'digestStored' => DigestSchedule::timeSource() === DigestSchedule::SOURCE_STORED,
            'nextRun' => DigestSchedule::nextRun(),
            'lastDigest' => DigestRun::query()->latest('id')->first(['id', 'entries_count', 'recipients_count', 'created_at']),
        ]);
    }

    public function updateDigestTime(UpdateDigestTimeRequest $request, ChangeSetting $change): RedirectResponse
    {
        Gate::authorize('administer');

        $time = $request->validated('digest_time');

        try {
            $change->handle(Settings::DIGEST_TIME, $time);
        } catch (DomainException $refusal) {
            return $this->refused($refusal, '#hora-resumen');
        }

        return redirect(route('admin.deliveries.index').'#hora-resumen')
            ->with('status', "El resumen diario se enviará a las {$time} (hora de Bogotá). Si hoy ya se intentó, el cambio rige desde mañana.");
    }

    public function restoreDigestTime(AdminWriteRequest $request, ChangeSetting $change): RedirectResponse
    {
        Gate::authorize('administer');

        try {
            $change->handle(Settings::DIGEST_TIME, null);
        } catch (DomainException $refusal) {
            return $this->refused($refusal, '#hora-resumen');
        }

        return redirect(route('admin.deliveries.index').'#hora-resumen')
            ->with('status', 'Se restauró el valor por defecto: '.DigestSchedule::effectiveTime().' (hora de Bogotá).');
    }

    public function retry(AdminWriteRequest $request, RetryOutboundEmail $retry, string $rowId): RedirectResponse
    {
        Gate::authorize('administer');

        try {
            $retry->handle($rowId);
        } catch (DomainException $refusal) {
            return $this->refused($refusal);
        }

        return redirect()->route('admin.deliveries.index')
            ->with('status', 'El correo volvió a la cola. Se enviará en cuanto el envío por Microsoft esté habilitado y configurado. '.self::DUPLICATE_HINT);
    }

    /**
     * What is in force, as switches and yes/no. Never a tenant id, client id, secret or address.
     *
     * @return array{mail: bool, inbound: bool, queue: string, graph: bool}
     */
    private static function configuration(): array
    {
        $configured = true;
        foreach (['tenant_id', 'client_id', 'client_secret', 'mailbox'] as $key) {
            $value = config('graph.'.$key);
            $configured = $configured && is_string($value) && trim($value) !== '';
        }

        return [
            'mail' => config('graph.enabled') === true,
            'inbound' => config('graph.inbound.enabled') === true,
            'queue' => (string) config('queue.default'),
            'graph' => $configured,
        ];
    }

    /**
     * `[#APP-24-0123456789abcdef]` becomes `[#APP-24-…]`: the token binds a reply to a recipient and must not be shown.
     */
    public static function mask(string $text): string
    {
        return (string) preg_replace('/\[#([A-Z]{2,4}-\d{1,3})-[0-9a-f]{16}\]/', '[#$1-…]', $text);
    }

    private function refused(DomainException $refusal, string $anchor = ''): RedirectResponse
    {
        return redirect(route('admin.deliveries.index').$anchor)
            ->with('admin_error', self::REFUSALS[$refusal->getMessage()] ?? 'No se pudo completar la acción.');
    }
}
