<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppRequest;
use App\Models\AppRequestMessage;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditRecorder;
use App\Support\GestionIa\RequestDesk;
use App\Support\GestionIa\RequestFlow;
use App\Support\GestionIa\TransitionNotAllowed;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The hub's bridge (docs/gestion-ia-api.md, contract 1.2): the office coordinators study the requests through it.
 *
 * - Only the bridge token reaches it (AuthenticateGestionIaToken:bridge). It reads every app's requests, but only those
 *   the area approver approved (security review L1): one waiting for approval, or turned down by the approver, is a 404.
 * - It lists, reads, posts a question (`con_preguntas`), classifies the risk (`alto` → `por_autorizar`, `bajo` →
 *   `en_desarrollo`), and moves a request to `en_desarrollo` or `rechazada`. Every move goes through RequestFlow as the
 *   actor `bridge`: it never leaves `por_autorizar` and never authorizes (409 `transition_not_allowed`).
 * - Every response carries roles, refs, states, texts and Tracker links only: never names, e-mails or image bytes.
 *   People and screenshots stay in the Tracker; the screenshot link needs a Tracker sign-in.
 * - Every change is audited with the actor «Gestión IA (puente)», channel `api`.
 */
class GestionIaBridgeController extends Controller
{
    public const ACTOR = 'Gestión IA (puente)';

    /** The most requests one list answer carries, oldest first. */
    public const MAX_LISTED = 100;

    public function index(Request $request): JsonResponse
    {
        $states = array_values(array_diff(RequestFlow::STATES, [AppRequest::STATUS_NEW, AppRequest::STATUS_TO_APPROVE]));
        $query = $request->validate([
            'app' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'string', Rule::in($states)],
        ]);

        $requests = AppRequest::query()
            ->with(['app:id,code', 'messages', 'deployment:id,external_id'])
            ->whereNotNull('approved_at')
            ->where('status', $query['status'] ?? AppRequest::STATUS_STUDY)
            ->when(isset($query['app']), fn ($builder) => $builder->whereHas('app', fn ($app) => $app->where('code', strtoupper((string) $query['app']))))
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(self::MAX_LISTED)
            ->get();

        return response()->json(['data' => $requests->map(fn (AppRequest $item) => $this->present($item))->values()->all()]);
    }

    public function show(string $ref): JsonResponse
    {
        return $this->answer($this->find($ref));
    }

    /** A question of the coordinator: the request goes to `con_preguntas` and the requester answers it in the panel. */
    public function question(Request $request, string $ref, RequestDesk $desk): JsonResponse
    {
        $body = (string) $request->validate(['body' => ['required', 'string', 'max:'.AppRequest::MAX_TEXT]])['body'];

        return $this->change($ref, function (AppRequest $item) use ($desk, $body): void {
            // Refused before the message is written: a request that cannot take a question keeps no stray message.
            $refusal = RequestFlow::refusal($item, AppRequest::STATUS_QUESTIONS, RequestFlow::BRIDGE);
            if ($refusal !== null) {
                throw new TransitionNotAllowed($refusal);
            }

            $desk->message($item, AppRequestMessage::SIDE_COORDINATOR, $body);
            AuditRecorder::record($item, (int) $item->app_id, 'asked', [], ['ref' => $item->ref, 'title' => $item->title]);
            RequestFlow::move($item, AppRequest::STATUS_QUESTIONS, RequestFlow::BRIDGE);
        });
    }

    /** The coordinator's risk classification (design §9.1): high waits for the owner, low goes to development. */
    public function risk(Request $request, string $ref): JsonResponse
    {
        $data = $request->validate([
            'risk' => ['required', 'string', Rule::in(array_keys(AppRequest::RISK_CLASSES))],
            'class' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                $classes = AppRequest::RISK_CLASSES[(string) $request->input('risk')] ?? [];
                if (! in_array($value, $classes, true)) {
                    $fail('The class must be one of the classes of that risk.');
                }
            }],
        ]);

        return $this->change($ref, function (AppRequest $item) use ($data): void {
            $high = $data['risk'] === AppRequest::RISK_HIGH;
            // Set before the move, so the guard of RequestFlow sees the new risk; saved by the move or not at all.
            $item->risk = $data['risk'];
            $item->risk_class = $data['class'];

            RequestFlow::move(
                $item,
                $high ? AppRequest::STATUS_TO_AUTHORIZE : AppRequest::STATUS_DEVELOPMENT,
                RequestFlow::BRIDGE,
                // A high risk classified again needs the owner again.
                $high ? ['authorized_by' => null, 'authorized_at' => null] : [],
                ['risk' => $data['risk'], 'class' => $data['class']],
            );
        });
    }

    /** `en_desarrollo` (low risk or authorized only) or `rechazada` with a reason the requester sees. */
    public function state(Request $request, string $ref): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', Rule::in([AppRequest::STATUS_DEVELOPMENT, AppRequest::STATUS_REJECTED])],
            'reason' => ['nullable', 'string', 'max:'.AppRequest::MAX_REASON, Rule::requiredIf($request->input('status') === AppRequest::STATUS_REJECTED)],
        ]);

        return $this->change($ref, function (AppRequest $item) use ($data): void {
            if ($data['status'] === AppRequest::STATUS_REJECTED) {
                RequestDesk::reject($item, RequestFlow::BRIDGE, AppRequest::SIDE_COORDINATOR, (string) $data['reason']);

                return;
            }

            RequestFlow::move($item, AppRequest::STATUS_DEVELOPMENT, RequestFlow::BRIDGE);
        });
    }

    /**
     * Runs a change on the locked request under the bridge's audit actor; a refused move is a 409 and changes nothing.
     *
     * @param  Closure(AppRequest): void  $change
     */
    private function change(string $ref, Closure $change): JsonResponse
    {
        try {
            $item = AuditContext::using(AuditContext::API, null, fn () => DB::transaction(function () use ($ref, $change): AppRequest {
                $item = AppRequest::query()->where('ref', $ref)->whereNotNull('approved_at')->lockForUpdate()->firstOrFail();
                $change($item);

                return $item;
            }), self::ACTOR);
        } catch (TransitionNotAllowed $e) {
            return ApiError::response(409, 'transition_not_allowed', $e->getMessage());
        }

        return $this->answer($item->fresh() ?? $item);
    }

    private function find(string $ref): AppRequest
    {
        return AppRequest::query()->where('ref', $ref)->whereNotNull('approved_at')->firstOrFail();
    }

    private function answer(AppRequest $item): JsonResponse
    {
        return response()->json(['data' => $this->present($item->loadMissing(['app:id,code', 'messages', 'deployment:id,external_id']))]);
    }

    /**
     * A request as the hub sees it: roles, refs, states, texts and Tracker links. Never a name, an e-mail, an account id,
     * a file path or image bytes.
     *
     * @return array<string, mixed>
     */
    private function present(AppRequest $item): array
    {
        $last = $item->messages->last();

        return [
            'ref' => $item->ref,
            'app' => $item->app?->code,
            'kind' => $item->kind,
            'status' => $item->status,
            'risk' => $item->risk,
            'risk_class' => $item->risk_class,
            'requester_role' => $item->requester_role_key,
            'title' => $item->title,
            'need' => $item->need,
            'purpose' => $item->purpose,
            'check' => $item->check_text === null ? null : ['text' => $item->check_text],
            'approved' => $item->approved_at !== null,
            'authorized' => $item->authorized_at !== null,
            'answered' => $last !== null && $last->isFromRequester(),
            'rejection' => $item->status === AppRequest::STATUS_REJECTED
                ? ['by' => $item->rejected_by_side, 'reason' => $item->rejection_reason]
                : null,
            'deployment' => $item->deployment?->external_id,
            'image_url' => $item->hasImage() ? route('gestion-ia.requests.image', $item->getKey()) : null,
            'tracker_url' => route('gestion-ia.requests.show', $item->getKey()),
            'messages' => $item->messages->map(fn (AppRequestMessage $message) => [
                'side' => $message->side,
                'body' => $message->body,
                'at' => $this->time($message->created_at),
            ])->values()->all(),
            'created_at' => $this->time($item->created_at),
            'updated_at' => $this->time($item->updated_at),
        ];
    }

    private function time(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? CarbonImmutable::instance($value)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }
}
