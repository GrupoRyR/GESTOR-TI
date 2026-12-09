<?php

use App\Http\Controllers\Admin\ActivityController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\CompanyTenantController;
use App\Http\Controllers\Admin\DeliveryController;
use App\Http\Controllers\Admin\IdentityController;
use App\Http\Controllers\Admin\InboundController;
use App\Http\Controllers\Admin\RecipientController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AppStatusController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\MicrosoftAuthController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\CorrectionController;
use App\Http\Controllers\CorrectionImageController;
use App\Http\Controllers\GestionIa\DeploymentController as GestionIaDeploymentController;
use App\Http\Controllers\GestionIa\PanelController;
use App\Http\Controllers\GestionIa\PanelRequestController;
use App\Http\Controllers\GestionIa\ProgressController;
use App\Http\Controllers\GestionIa\ProjectRoleController;
use App\Http\Controllers\GestionIa\RequestController as GestionIaRequestController;
use App\Http\Controllers\GestionIa\TaskController as GestionIaTaskController;
use App\Http\Controllers\GestionIa\WidgetController;
use App\Http\Controllers\ModuleController;
use App\Http\Controllers\PersonController;
use App\Http\Controllers\TrackedAppController;
use App\Http\Controllers\TrackerController;
use App\Http\Middleware\EnsureGestionIaOwner;
use App\Http\Middleware\EnsureIdentityIsValid;
use App\Models\AppRequest;
use Illuminate\Support\Facades\Route;

// Pages for signed-in users re-check the session's identity on every request.
Route::middleware(['auth', EnsureIdentityIsValid::class])->group(function () {
    Route::get('/', [TrackerController::class, 'index'])->name('home');

    // `create` must be declared before `{app}`, or it would be read as an app code.
    Route::get('/apps/create', [TrackedAppController::class, 'create'])->name('apps.create');
    Route::post('/apps', [TrackedAppController::class, 'store'])->middleware('throttle:app-writes')->name('apps.store');

    // Apps are addressed by their unique code (APP-05), see TrackedApp::getRouteKeyName().
    Route::get('/apps/{app}', [TrackedAppController::class, 'show'])->name('apps.show');
    Route::get('/apps/{app}/edit', [TrackedAppController::class, 'edit'])->name('apps.edit');
    Route::put('/apps/{app}', [TrackedAppController::class, 'update'])->middleware('throttle:app-writes')->name('apps.update');
    // Moves an app to another status from a board card (no JavaScript: one POST form per target).
    Route::post('/apps/{app}/estado', [AppStatusController::class, 'update'])->middleware('throttle:app-writes')->name('apps.status.update');
    // Corrections of an app: add, mark as done, reopen, delete. The correction is a plain number inside its app
    // (looked up after the `update` ability is checked, so 403 comes before 404 and another app's id is a 404).
    Route::post('/apps/{app}/correcciones', [CorrectionController::class, 'store'])->middleware('throttle:app-writes')->name('apps.corrections.store');
    Route::put('/apps/{app}/correcciones/{correctionId}/responsable', [CorrectionController::class, 'assign'])
        ->whereNumber('correctionId')->middleware('throttle:app-writes')->name('apps.corrections.assign');
    Route::post('/apps/{app}/correcciones/{correctionId}/completar', [CorrectionController::class, 'complete'])
        ->whereNumber('correctionId')->middleware('throttle:app-writes')->name('apps.corrections.complete');
    Route::post('/apps/{app}/correcciones/{correctionId}/reabrir', [CorrectionController::class, 'reopen'])
        ->whereNumber('correctionId')->middleware('throttle:app-writes')->name('apps.corrections.reopen');
    // The kanban stage (a card dropped on a column) and the two dates of a correction.
    Route::put('/apps/{app}/correcciones/{correctionId}/etapa', [CorrectionController::class, 'stage'])
        ->whereNumber('correctionId')->middleware('throttle:app-writes')->name('apps.corrections.stage');
    Route::put('/apps/{app}/correcciones/{correctionId}/fechas', [CorrectionController::class, 'dates'])
        ->whereNumber('correctionId')->middleware('throttle:app-writes')->name('apps.corrections.dates');
    Route::delete('/apps/{app}/correcciones/{correctionId}', [CorrectionController::class, 'destroy'])
        ->whereNumber('correctionId')->middleware('throttle:app-writes')->name('apps.corrections.destroy');
    // The one picture of a correction: add or replace, remove (both need the `update` ability) and see it (any signed-in
    // role that can open the app). The file is on the private disk: this GET is the only way to read it.
    Route::post('/apps/{app}/correcciones/{correctionId}/imagen', [CorrectionImageController::class, 'store'])
        ->whereNumber('correctionId')->middleware('throttle:app-writes')->name('apps.corrections.image.store');
    Route::delete('/apps/{app}/correcciones/{correctionId}/imagen', [CorrectionImageController::class, 'destroy'])
        ->whereNumber('correctionId')->middleware('throttle:app-writes')->name('apps.corrections.image.destroy');
    Route::get('/apps/{app}/correcciones/{correctionId}/imagen', [CorrectionImageController::class, 'show'])
        ->whereNumber('correctionId')->name('apps.corrections.image.show');
    // Module catalog of an app: add, rename, remove. Same addressing rules as the corrections.
    Route::post('/apps/{app}/modulos', [ModuleController::class, 'store'])->middleware('throttle:app-writes')->name('apps.modules.store');
    Route::put('/apps/{app}/modulos/{moduleId}', [ModuleController::class, 'update'])
        ->whereNumber('moduleId')->middleware('throttle:app-writes')->name('apps.modules.update');
    Route::delete('/apps/{app}/modulos/{moduleId}', [ModuleController::class, 'destroy'])
        ->whereNumber('moduleId')->middleware('throttle:app-writes')->name('apps.modules.destroy');
    // Adds a person to the catalog of responsibles from the create / edit form (the button posts the whole form;
    // the edit form carries `_method=PUT`, hence both methods). Not tied to one app: the catalog is shared.
    Route::match(['POST', 'PUT'], '/responsables', [PersonController::class, 'store'])->middleware('throttle:app-writes')->name('people.store');
    Route::post('/apps/{app}/comments', [CommentController::class, 'store'])
        ->middleware('throttle:comments')
        ->name('apps.comments.store');
});

// Administration (Admin role only). The `administer` gate is checked here and again in each controller and
// form request. Writes share the `admin-writes` limiter. Request and identity ids are plain numbers, not
// bound models, so a record another admin already resolved answers with a message instead of a 404, and a
// non-admin gets 403 for an id that does not exist (implicit binding would run before the gate and answer 404).
Route::middleware(['auth', EnsureIdentityIsValid::class, 'can:administer'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [AdminController::class, 'index'])->name('index');

    Route::get('identidades', [IdentityController::class, 'index'])->name('identities.index');
    Route::post('identidades/solicitudes/{requestId}/aprobar', [IdentityController::class, 'approve'])
        ->whereNumber('requestId')->middleware('throttle:admin-writes')->name('identities.approve');
    Route::delete('identidades/solicitudes/{requestId}', [IdentityController::class, 'reject'])
        ->whereNumber('requestId')->middleware('throttle:admin-writes')->name('identities.reject');
    Route::delete('identidades/{identityId}', [IdentityController::class, 'unlink'])
        ->whereNumber('identityId')->middleware('throttle:admin-writes')->name('identities.unlink');

    Route::get('empresas', [CompanyTenantController::class, 'index'])->name('companies.index');
    Route::put('empresas/{companyId}/tenant', [CompanyTenantController::class, 'update'])
        ->whereNumber('companyId')->middleware('throttle:admin-writes')->name('companies.tenant.update');

    Route::get('usuarios', [UserController::class, 'index'])->name('users.index');
    Route::post('usuarios', [UserController::class, 'store'])->middleware('throttle:admin-writes')->name('users.store');
    Route::put('usuarios/{userId}/rol', [UserController::class, 'updateRole'])
        ->whereNumber('userId')->middleware('throttle:admin-writes')->name('users.role.update');

    // Deliveries: status of the outbox and the effective mail configuration, the digest time, and retry of a failed row.
    // The two fixed `hora-resumen` paths are declared before the numeric `{rowId}` one; ids are plain numbers (403 before 404).
    Route::get('envios', [DeliveryController::class, 'index'])->name('deliveries.index');
    Route::put('envios/hora-resumen', [DeliveryController::class, 'updateDigestTime'])
        ->middleware('throttle:admin-writes')->name('deliveries.digest-time.update');
    Route::delete('envios/hora-resumen', [DeliveryController::class, 'restoreDigestTime'])
        ->middleware('throttle:admin-writes')->name('deliveries.digest-time.restore');
    Route::post('envios/{rowId}/reintentar', [DeliveryController::class, 'retry'])
        ->whereNumber('rowId')->middleware('throttle:admin-writes')->name('deliveries.retry');

    // Read only: the inbound ledger and the admin entries of the audit log.
    Route::get('respuestas', [InboundController::class, 'index'])->name('inbound.index');
    Route::get('actividad', [ActivityController::class, 'index'])->name('activity.index');

    Route::get('destinatarios', [RecipientController::class, 'index'])->name('recipients.index');
    Route::post('destinatarios', [RecipientController::class, 'store'])->middleware('throttle:admin-writes')->name('recipients.store');
    Route::put('destinatarios/{recipientId}', [RecipientController::class, 'setActive'])
        ->whereNumber('recipientId')->middleware('throttle:admin-writes')->name('recipients.active.update');
    Route::delete('destinatarios/{recipientId}', [RecipientController::class, 'destroy'])
        ->whereNumber('recipientId')->middleware('throttle:admin-writes')->name('recipients.destroy');
});

// Gestión IA (G1): the deliveries of every app (Admin and Gerencia) and the roles of each project (Admin only). Ids are
// plain numbers looked up after the gate, so 403 comes before 404. Writes share the `admin-writes` limiter.
Route::middleware(['auth', EnsureIdentityIsValid::class, 'can:view-gestion-ia'])->prefix('gestion-ia')->name('gestion-ia.')->group(function () {
    Route::get('/', [GestionIaDeploymentController::class, 'index'])->name('deployments.index');
    Route::get('entregas/{deploymentId}', [GestionIaDeploymentController::class, 'show'])->whereNumber('deploymentId')->name('deployments.show');
    // G3 B3: every request (Admin and Gerencia read; only an Admin authorizes or rejects a high-risk one, below).
    Route::get('solicitudes', [GestionIaRequestController::class, 'index'])->name('requests.index');
    Route::get('solicitudes/{requestId}', [GestionIaRequestController::class, 'show'])->whereNumber('requestId')->name('requests.show');
    Route::get('solicitudes/{requestId}/captura', [GestionIaRequestController::class, 'image'])->whereNumber('requestId')->name('requests.image');
    // G6b «Progreso»: the progress board, read only, same gate (Admin and Gerencia). An office is the hub's office id
    // (contract 1.4 rule); an unknown or archived one is a 404.
    Route::get('progreso', [ProgressController::class, 'index'])->name('progress.index');
    Route::get('progreso/presentar', [ProgressController::class, 'present'])->name('progress.present');
    Route::get('progreso/oficina/{office}', [ProgressController::class, 'show'])->where('office', '[a-z0-9][a-z0-9._-]{0,39}')->name('progress.show');

    Route::middleware('can:manage-gestion-ia')->group(function () {
        // G2: only an admin changes a verification once it was sent, by putting the check back to pending.
        Route::put('entregas/{deploymentId}/pruebas/{checkId}/pendiente', [GestionIaDeploymentController::class, 'resetCheck'])
            ->whereNumber(['deploymentId', 'checkId'])->middleware('throttle:admin-writes')->name('deployments.checks.reset');
        // G3: the owner's one-tap authorization of a high-risk request, only by a signed-in Admin (this group's gates).
        Route::put('solicitudes/{requestId}/autorizar', [GestionIaRequestController::class, 'authorizeRequest'])
            ->whereNumber('requestId')->middleware('throttle:admin-writes')->name('requests.authorize');
        Route::put('solicitudes/{requestId}/rechazar', [GestionIaRequestController::class, 'reject'])
            ->whereNumber('requestId')->middleware('throttle:admin-writes')->name('requests.reject');
        Route::get('roles', [ProjectRoleController::class, 'index'])->name('roles.index');
        Route::post('roles', [ProjectRoleController::class, 'store'])->middleware('throttle:admin-writes')->name('roles.store');
        Route::put('roles/{roleId}/aprobador', [ProjectRoleController::class, 'approver'])
            ->whereNumber('roleId')->middleware('throttle:admin-writes')->name('roles.approver');
        Route::delete('roles/{roleId}', [ProjectRoleController::class, 'destroy'])
            ->whereNumber('roleId')->middleware('throttle:admin-writes')->name('roles.destroy');
        Route::post('roles/{roleId}/personas', [ProjectRoleController::class, 'storeMember'])
            ->whereNumber('roleId')->middleware('throttle:admin-writes')->name('roles.members.store');
        Route::delete('roles/{roleId}/personas/{memberId}', [ProjectRoleController::class, 'destroyMember'])
            ->whereNumber(['roleId', 'memberId'])->middleware('throttle:admin-writes')->name('roles.members.destroy');
    });
});

// Gestión IA (G4b): «Mis pendientes», the owner's manual to-dos copied from the hub. ONE account only: EnsureGestionIaOwner
// runs first and answers 404 to every signed-in user who is not the owner (other Admins included) and to a member-only
// panel session; a guest goes on to `auth` and the sign-in page. «Hecho» is a PUT, never a GET.
Route::middleware([EnsureGestionIaOwner::class, 'auth', EnsureIdentityIsValid::class])->prefix('gestion-ia/pendientes')->name('gestion-ia.tasks.')->group(function () {
    Route::get('/', [GestionIaTaskController::class, 'index'])->name('index');
    Route::put('{taskId}/hecho', [GestionIaTaskController::class, 'done'])
        ->whereNumber('taskId')->middleware('throttle:admin-writes')->name('done');
});

// Gestión IA (G2): the verification panel of an app, embedded in the app by widget.js. No `auth` middleware on purpose:
// PanelController asks PanelViewer who is looking (a signed-in user with a valid identity, or a member-only session of a
// person in a project role) and answers the sign-in screen, 403 or the checks. A member-only session is never a login, so
// every route above still sends it to the sign-in page. Only the panel's pages and form answers may be framed
// (SecurityHeaders), never the screenshot of a request.
Route::prefix('gestion-ia/panel/{app}')->name('gestion-ia.panel.')->group(function () {
    Route::get('/', [PanelController::class, 'show'])->name('show');
    // 60 a minute per address: many verifiers may share one office NAT on the first day.
    Route::get('entrar', [PanelController::class, 'signIn'])->middleware('throttle:60,1')->name('sign-in');
    Route::post('salir', [PanelController::class, 'signOut'])->middleware('throttle:gestion-ia-panel')->name('sign-out');
    Route::get('listo', [PanelController::class, 'done'])->name('done');
    Route::get('estado', [PanelController::class, 'status'])->middleware('throttle:gestion-ia-panel-status')->name('status');
    Route::post('pruebas/{checkId}/funciona', [PanelController::class, 'pass'])
        ->whereNumber('checkId')->middleware('throttle:gestion-ia-panel')->name('checks.pass');
    Route::post('pruebas/{checkId}/no-funciona', [PanelController::class, 'fail'])
        ->whereNumber('checkId')->middleware('throttle:gestion-ia-panel')->name('checks.fail');

    // G3: requests and improvements (A3-A5) and the area approver's «Por aprobar». `{ref}` is a request's public
    // reference; anything else is a 404 before the controller.
    $ref = AppRequest::REF_ROUTE;
    Route::get('solicitudes', [PanelRequestController::class, 'index'])->name('requests.index');
    Route::get('solicitudes/nueva', [PanelRequestController::class, 'create'])->name('requests.create');
    Route::post('solicitudes', [PanelRequestController::class, 'store'])->middleware('throttle:gestion-ia-requests')->name('requests.store');
    Route::get('solicitudes/{ref}', [PanelRequestController::class, 'show'])->where('ref', $ref)->name('requests.show');
    Route::post('solicitudes/{ref}/respuesta', [PanelRequestController::class, 'answer'])
        ->where('ref', $ref)->middleware('throttle:gestion-ia-panel')->name('requests.answer');
    Route::get('solicitudes/{ref}/captura', [PanelRequestController::class, 'image'])->where('ref', $ref)->name('requests.image');
    Route::get('aprobar', [PanelRequestController::class, 'approvals'])->name('approvals.index');
    Route::post('aprobar/{ref}/aprobar', [PanelRequestController::class, 'approve'])
        ->where('ref', $ref)->middleware('throttle:gestion-ia-panel')->name('approvals.approve');
    Route::post('aprobar/{ref}/rechazar', [PanelRequestController::class, 'reject'])
        ->where('ref', $ref)->middleware('throttle:gestion-ia-panel')->name('approvals.reject');
});

// The launcher that host apps include (contract 1.1). Public, no session and no cookie: the same file for every visitor.
Route::get('gestion-ia/widget.js', [WidgetController::class, 'script'])->withoutMiddleware('web')->name('gestion-ia.widget.script');
Route::get('gestion-ia/widget.css', [WidgetController::class, 'style'])->withoutMiddleware('web')->name('gestion-ia.widget.style');

// Deliberately without EnsureIdentityIsValid: an invalid session must still be
// able to sign out. POST only; the web group's CSRF middleware protects it.
Route::middleware('auth')->post('/logout', LogoutController::class)->name('logout');

Route::middleware('guest')->get('/login', [LoginController::class, 'show'])->name('login');

// Open to guests and signed-in users alike; both are rate limited per client.
Route::middleware('throttle:20,1')->prefix('auth/microsoft')->group(function () {
    Route::get('redirect', [MicrosoftAuthController::class, 'redirect'])->name('auth.microsoft.redirect');
    Route::get('callback', [MicrosoftAuthController::class, 'callback'])->name('auth.microsoft.callback');
});
