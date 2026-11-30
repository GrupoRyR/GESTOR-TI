<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminWriteRequest;
use App\Mail\Reply\InboxCursor;
use App\Mail\Reply\PollHeartbeat;
use App\Models\Comment;
use App\Models\InboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * The inbound ledger, read only: what the reply poller did with the messages it looked at. The ledger holds no bodies
 * and this page never selects the Message-ID or the Graph id either.
 *
 * What the poller keeps (read from PollReplies, InboxCursor and PollHeartbeat): a forward cursor and a heartbeat (when it last
 * ran, how it ended, how many messages it listed), both in the cache, and the ledger. The heartbeat is information only: if the
 * cache is down or was wiped the page says there is no record. With the inbox enabled, a last run older than ten minutes is
 * flagged, because the cron or the poller is then probably not running. Nothing is invented.
 */
class InboundController extends Controller
{
    /** Most rows shown. */
    private const LIMIT = 50;

    private const DAYS = 7;

    private const MAX_SUBJECT = 120;

    public const OUTCOMES = [
        InboundMessage::OUTCOME_COMMENTED => 'Comentario creado',
        InboundMessage::OUTCOME_IGNORED => 'Ignorado',
        InboundMessage::OUTCOME_ERROR => 'Error',
    ];

    public function index(AdminWriteRequest $request): View
    {
        Gate::authorize('administer');

        $enabled = config('graph.inbound.enabled') === true;
        $beat = PollHeartbeat::read();

        $groups = InboundMessage::query()
            ->where('received_at', '>=', now()->subDays(self::DAYS))
            ->selectRaw('outcome, reason, count(*) as total')
            ->groupBy('outcome', 'reason')
            ->orderByDesc('total')->orderBy('outcome')->orderBy('reason')
            ->get();

        $rows = InboundMessage::query()
            // Deliberately not the Message-ID or the Graph id.
            ->select(['id', 'received_at', 'sender', 'subject', 'outcome', 'reason', 'comment_id'])
            ->orderByDesc('received_at')->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();

        $commentIds = $rows->pluck('comment_id')->filter()->all();

        return view('admin.inbound', [
            'outcomes' => self::OUTCOMES,
            'groups' => $groups,
            'weekTotal' => (int) $groups->sum('total'),
            'days' => self::DAYS,
            'rows' => $rows,
            'total' => InboundMessage::query()->count(),
            'subjects' => $rows->mapWithKeys(fn (InboundMessage $row) => [$row->id => $row->subject === null ? null : Str::limit(DeliveryController::mask($row->subject), self::MAX_SUBJECT, '…')]),
            'appCodes' => $commentIds === [] ? collect() : Comment::query()->whereIn('id', $commentIds)->with('app:id,code')->get(['id', 'app_id'])->mapWithKeys(fn (Comment $comment) => [$comment->id => $comment->app?->code]),
            'inboundEnabled' => $enabled,
            'heartbeat' => $beat,
            'heartbeatStale' => $enabled && PollHeartbeat::isStale($beat),
            'staleMinutes' => PollHeartbeat::STALE_AFTER_MINUTES,
            'cursor' => $this->cursor(),
            'newest' => InboundMessage::query()->max('received_at'),
        ]);
    }

    private function cursor(): ?CarbonImmutable
    {
        try {
            return InboxCursor::get()?->setTimezone('America/Bogota');
        } catch (Throwable) {
            return null;
        }
    }
}
