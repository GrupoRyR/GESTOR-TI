<?php

use App\Http\Controllers\Api\GestionIaBridgeChangesController;
use App\Http\Controllers\Api\GestionIaBridgeController;
use App\Http\Controllers\Api\GestionIaBridgeProjectController;
use App\Http\Controllers\Api\GestionIaBridgeTaskController;
use App\Http\Controllers\Api\GestionIaDeploymentController;
use App\Http\Controllers\Api\PanelItemController;
use App\Http\Middleware\AuthenticateGestionIaToken;
use App\Http\Middleware\AuthenticatePanelToken;
use App\Http\Middleware\LimitRequestBody;
use App\Models\AppRequest;
use App\Models\GestionIaToken;
use Illuminate\Support\Facades\Route;

// The Panel API (docs/panel-api.md). Served under /api. No session, no sign-in: only the Panel's bearer token.
// `{ref}` is the caller's reference (for example E10); anything that is not a valid one is a 404 before the controller.
Route::prefix('v1/panel')->middleware(AuthenticatePanelToken::class)->name('api.panel.')->group(function () {
    $ref = '[A-Za-z0-9][A-Za-z0-9._-]{0,63}';

    Route::get('items', [PanelItemController::class, 'index'])->name('items.index');
    Route::post('items', [PanelItemController::class, 'store'])->name('items.store');
    Route::get('items/{ref}', [PanelItemController::class, 'show'])->where('ref', $ref)->name('items.show');
    Route::post('items/{ref}/complete', [PanelItemController::class, 'complete'])->where('ref', $ref)->name('items.complete');
    Route::post('items/{ref}/reopen', [PanelItemController::class, 'reopen'])->where('ref', $ref)->name('items.reopen');
    Route::post('items/{ref}/image', [PanelItemController::class, 'image'])->where('ref', $ref)
        ->middleware('throttle:20,1')->name('items.image');
});

// Gestión IA (docs/gestion-ia-api.md): an office coordinator sends each deployment record of its app with that app's
// project token, and reads back the state of its checks. `{id}` is the record's id; anything else is a 404.
Route::prefix('v1/gestion-ia')->middleware(AuthenticateGestionIaToken::class)->name('api.gestion-ia.')->group(function () {
    Route::post('deployments', [GestionIaDeploymentController::class, 'store'])->name('deployments.store');
    Route::get('deployments/{id}', [GestionIaDeploymentController::class, 'show'])
        ->where('id', '[A-Za-z0-9][A-Za-z0-9._-]{0,99}')->name('deployments.show');
});

// Gestión IA G3 (contract 1.2): the hub's bridge. Only the bridge token (scope `bridge`), the same HTTPS rule and limits.
// It lists, reads, asks about, classifies and moves requests; it never authorizes and never leaves `por_autorizar`
// (RequestFlow). `{ref}` is a request's public reference; anything else is a 404 before the controller.
Route::prefix('v1/gestion-ia/bridge')->middleware(AuthenticateGestionIaToken::class.':'.GestionIaToken::SCOPE_BRIDGE)
    ->name('api.gestion-ia.bridge.')->group(function () {
        $ref = AppRequest::REF_ROUTE;

        Route::get('requests', [GestionIaBridgeController::class, 'index'])->name('requests.index');
        Route::get('requests/{ref}', [GestionIaBridgeController::class, 'show'])->where('ref', $ref)->name('requests.show');
        Route::post('requests/{ref}/questions', [GestionIaBridgeController::class, 'question'])->where('ref', $ref)->name('requests.question');
        Route::post('requests/{ref}/risk', [GestionIaBridgeController::class, 'risk'])->where('ref', $ref)->name('requests.risk');
        Route::post('requests/{ref}/state', [GestionIaBridgeController::class, 'state'])->where('ref', $ref)->name('requests.state');

        // G4b (contract 1.3): the owner's manual to-dos. The hub publishes its list and takes back the «Hecho» marks.
        // The body is capped before it is decoded: 200 tasks at every field limit would be several MB.
        Route::put('tasks', [GestionIaBridgeTaskController::class, 'publish'])
            ->middleware(LimitRequestBody::class.':'.LimitRequestBody::DEFAULT_BYTES)->name('tasks.publish');
        Route::get('tasks/marks', [GestionIaBridgeTaskController::class, 'marks'])->name('tasks.marks');
        Route::post('tasks/marks/taken', [GestionIaBridgeTaskController::class, 'taken'])->name('tasks.taken');

        // G6a (contract 1.4): every office's progress in one body (milestones and steps); what it stops sending is archived.
        // The body is capped before it is decoded, as for the tasks.
        Route::put('projects', [GestionIaBridgeProjectController::class, 'publish'])
            ->middleware(LimitRequestBody::class.':'.LimitRequestBody::DEFAULT_BYTES)->name('projects.publish');
    });

// Contract 1.5 (T2): the hub's cheap «anything new?» poll. Same bridge token and HTTPS rule, but its own bucket of 10 calls
// a minute per token (AuthenticateGestionIaToken::BUCKET_CHANGES), apart from the 60 of the routes above. Counts and an
// opaque cursor only (App\Support\GestionIa\BridgeChanges).
Route::get('v1/gestion-ia/bridge/changes', [GestionIaBridgeChangesController::class, 'show'])
    ->middleware(AuthenticateGestionIaToken::class.':'.GestionIaToken::SCOPE_BRIDGE.','.AuthenticateGestionIaToken::BUCKET_CHANGES)
    ->name('api.gestion-ia.bridge.changes');
