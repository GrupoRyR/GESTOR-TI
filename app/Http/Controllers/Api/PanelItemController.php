<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\CorrectionController;
use App\Http\Middleware\AuthenticatePanelToken;
use App\Http\Requests\Api\CompletePanelItemRequest;
use App\Http\Requests\Api\ImagePanelItemRequest;
use App\Http\Requests\Api\ListPanelItemsRequest;
use App\Http\Requests\Api\StorePanelItemRequest;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Support\Audit\AuditContext;
use App\Support\Corrections\CorrectionImageStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The Panel API (docs/panel-api.md): create, list, show, complete and reopen the items of ONE app, and give an item its
 * picture.
 *
 * - The app is the one the token was issued for (request attribute set by AuthenticatePanelToken); no id or code of an app
 *   is ever read from the request. Every lookup goes through `$app->corrections()`, so another app's item is a 404.
 * - An item is a Correction addressed by its external reference (`ref`, uppercased). Items made on the web have none and
 *   cannot be reached by reference.
 * - Writes run inside AuditContext::using('api', ...) with the Panel's label, so App\Observers\CorrectionObserver records them
 *   with a recognizable actor. The row is locked while it changes, and completing / reopening are idempotent.
 * - The picture rules are the web's (CorrectionImageStore). A done item keeps its picture: reopen it first.
 */
class PanelItemController extends Controller
{
    public function index(ListPanelItemsRequest $request): JsonResponse
    {
        $app = $this->app($request);
        $perPage = (int) $request->input('per_page', ListPanelItemsRequest::DEFAULT_PER_PAGE);
        $page = (int) $request->input('page', 1);

        $query = $app->corrections();
        foreach (['status', 'kind'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->input($filter));
            }
        }
        if ($request->filled('ref')) {
            $query->where('external_ref', $request->input('ref'));
        }

        $total = (clone $query)->count();
        $items = $query->orderBy('id')->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $items->map(fn (Correction $item) => $this->present($item))->values()->all(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ]);
    }

    public function show(Request $request, string $ref): JsonResponse
    {
        $item = $this->app($request)->corrections()->where('external_ref', strtoupper($ref))->firstOrFail();

        return response()->json(['data' => $this->present($item)]);
    }

    /**
     * Idempotent: an existing reference answers 200 with that item (409 when the request disagrees with it) and changes
     * nothing, not even its picture (use the image route). The unique key (app, reference) settles a race.
     */
    public function store(StorePanelItemRequest $request, CorrectionImageStore $images): JsonResponse
    {
        $app = $this->app($request);
        $ref = (string) $request->validated('ref');
        $kind = (string) $request->validated('kind');
        $description = $request->description();

        $existing = $app->corrections()->where('external_ref', $ref)->first();
        if ($existing !== null) {
            return $this->replay($existing, $kind, $description);
        }

        // Written first and removed again when the item cannot be saved, as the web does.
        $file = $request->file('image');
        $picture = $file instanceof UploadedFile ? $images->put($file, (int) $app->getKey()) : null;

        try {
            $item = $this->asPanel(fn () => DB::transaction(function () use ($app, $ref, $kind, $description, $picture): Correction {
                if ($app->corrections()->count() >= CorrectionController::MAX_PER_APP) {
                    throw new HttpResponseException(ApiError::response(422, 'app_full', 'The app already has '.CorrectionController::MAX_PER_APP.' items.'));
                }

                $correction = new Correction(['description' => $description]);
                // Assigned by trusted code, never mass assigned from input.
                $correction->app_id = $app->getKey();
                $correction->status = Correction::STATUS_PENDING;
                $correction->kind = $kind;
                $correction->external_ref = $ref;

                if ($picture !== null) {
                    $correction->image_path = $picture['path'];
                    $correction->image_mime = $picture['mime'];
                }

                $correction->save();

                return $correction;
            }));
        } catch (UniqueConstraintViolationException) {
            // Someone created the same reference between the look above and the insert: that item wins.
            if ($picture !== null) {
                $images->forgetNow($picture['path']);
            }

            return $this->replay($app->corrections()->where('external_ref', $ref)->firstOrFail(), $kind, $description);
        } catch (Throwable $e) {
            if ($picture !== null) {
                $images->forgetNow($picture['path']);
            }

            throw $e;
        }

        return response()->json(['data' => $this->present($item->refresh()), 'created' => true], 201);
    }

    public function complete(CompletePanelItemRequest $request, string $ref): JsonResponse
    {
        $app = $this->app($request);
        $note = (string) $request->validated('note');

        [$item, $changed] = $this->asPanel(fn () => DB::transaction(function () use ($app, $ref, $note): array {
            $item = $app->corrections()->where('external_ref', strtoupper($ref))->lockForUpdate()->firstOrFail();

            if ($item->isDone()) {
                return [$item, false];
            }

            $item->complete(null, $note);

            return [$item, true];
        }));

        return response()->json(['data' => $this->present($item), 'changed' => $changed]);
    }

    public function reopen(Request $request, string $ref): JsonResponse
    {
        $app = $this->app($request);

        [$item, $changed] = $this->asPanel(fn () => DB::transaction(function () use ($app, $ref): array {
            $item = $app->corrections()->where('external_ref', strtoupper($ref))->lockForUpdate()->firstOrFail();

            if (! $item->isDone()) {
                return [$item, false];
            }

            $item->reopen();

            return [$item, true];
        }));

        return response()->json(['data' => $this->present($item), 'changed' => $changed]);
    }

    public function image(ImagePanelItemRequest $request, string $ref, CorrectionImageStore $images): JsonResponse
    {
        $app = $this->app($request);
        $file = $request->file('image');
        if (! $file instanceof UploadedFile) {
            abort(422);
        }

        $newPath = null;

        try {
            $item = $this->asPanel(fn () => DB::transaction(function () use ($app, $ref, $images, $file, &$newPath): Correction {
                $item = $app->corrections()->where('external_ref', strtoupper($ref))->lockForUpdate()->firstOrFail();

                if ($item->isDone()) {
                    throw new HttpResponseException(ApiError::response(409, 'item_done', 'The item is already completed. Reopen it to change its image.'));
                }

                $images->attach($item, $file, $newPath);

                return $item;
            }));
        } catch (Throwable $e) {
            // The change did not commit: the file written for it must not stay behind.
            if ($newPath !== null) {
                $images->forgetNow($newPath);
            }

            throw $e;
        }

        return response()->json(['data' => $this->present($item)]);
    }

    private function app(Request $request): TrackedApp
    {
        $app = $request->attributes->get(AuthenticatePanelToken::APP_ATTRIBUTE);

        return $app instanceof TrackedApp ? $app : abort(401);
    }

    /**
     * Runs a write with the Panel as the audit actor.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function asPanel(callable $callback): mixed
    {
        return AuditContext::using(AuditContext::API, null, $callback, (string) config('panel_api.actor_label'));
    }

    private function replay(Correction $existing, string $kind, string $description): JsonResponse
    {
        if ($existing->getAttribute('kind') !== $kind || $existing->description !== $description) {
            return ApiError::response(409, 'reference_conflict', 'That reference already exists with a different kind or text.');
        }

        return response()->json(['data' => $this->present($existing), 'created' => false]);
    }

    /**
     * The item as the API shows it. The text is split back into title (first line) and details (the rest).
     *
     * @return array<string, mixed>
     */
    private function present(Correction $item): array
    {
        $parts = explode("\n", (string) $item->description, 2);
        $details = isset($parts[1]) ? trim($parts[1]) : '';

        return [
            'id' => $item->getKey(),
            'ref' => $item->getAttribute('external_ref'),
            'kind' => $item->getAttribute('kind'),
            'status' => $item->getAttribute('status'),
            'title' => $parts[0],
            'details' => $details === '' ? null : $details,
            'has_image' => $item->hasImage(),
            'completion_note' => $item->getAttribute('completion_note'),
            'completed_at' => $this->time($item->completed_at),
            'created_at' => $this->time($item->created_at),
            'updated_at' => $this->time($item->updated_at),
        ];
    }

    private function time(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? CarbonImmutable::instance($value)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }
}
