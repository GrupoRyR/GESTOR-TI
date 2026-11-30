<?php

namespace App\Http\Controllers\Admin;

use App\Actions\AddNotificationRecipient;
use App\Actions\RemoveNotificationRecipient;
use App\Actions\SetNotificationRecipientActive;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminWriteRequest;
use App\Http\Requests\Admin\SetRecipientActiveRequest;
use App\Http\Requests\Admin\StoreRecipientRequest;
use App\Models\NotificationRecipient;
use App\Models\User;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Notification recipients per kind of e-mail: list, add, switch on and off, remove. The rules live in the actions.
 */
class RecipientController extends Controller
{
    /** Kind => Spanish name, in display order. */
    public const KINDS = [
        NotificationRecipient::KIND_NEW_APP => 'Aplicación nueva',
        NotificationRecipient::KIND_DAILY_DIGEST => 'Resumen diario',
    ];

    /** @var array<string, string> */
    private const REFUSALS = [
        AddNotificationRecipient::DUPLICATE => 'Ese correo ya recibe este aviso.',
        AddNotificationRecipient::INVALID_KIND => 'Elige el aviso.',
        AddNotificationRecipient::INVALID_EMAIL => 'El correo no es válido.',
        AddNotificationRecipient::USER_GONE => 'Ese usuario ya no existe.',
        SetNotificationRecipientActive::RECIPIENT_GONE => 'Ese destinatario ya no existe: otra persona lo quitó.',
    ];

    /** @var array<string, array{string, string}> refusal => [form field, message] */
    private const FIELD_REFUSALS = [
        AddNotificationRecipient::LINK_UNCONFIRMED => ['confirm_link', 'Confirma que entiendes que cualquiera con acceso a este buzón podrá comentar como este usuario, o elige una dirección que sea del usuario.'],
        AddNotificationRecipient::ADDRESS_LINKED_TO_OTHER => ['user_id', 'Esa dirección ya está vinculada a otro usuario. Con dos usuarios detrás de una dirección, sus respuestas por correo se rechazan por ambiguas.'],
    ];

    public function index(AdminWriteRequest $request): View
    {
        Gate::authorize('administer');

        $recipients = NotificationRecipient::query()->with('user:id,name,email')->orderBy('email')->orderBy('id')->get()->groupBy('kind');

        return view('admin.recipients', [
            'kinds' => self::KINDS,
            'recipients' => $recipients,
            'users' => User::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'email']),
        ]);
    }

    public function store(StoreRecipientRequest $request, AddNotificationRecipient $add): RedirectResponse
    {
        Gate::authorize('administer');

        $userId = $request->validated('user_id');

        try {
            $recipient = $add->handle(
                $request->validated('kind'),
                $request->validated('email'),
                $userId === null ? null : (int) $userId,
                $request->validated('confirm_link') === '1',
            );
        } catch (DomainException $refusal) {
            // A problem with the form fields: back to the form, with what was typed and the message on the field.
            if (isset(self::FIELD_REFUSALS[$refusal->getMessage()])) {
                [$field, $message] = self::FIELD_REFUSALS[$refusal->getMessage()];

                return redirect(route('admin.recipients.index').'#nuevo-destinatario')
                    ->withInput($request->only(['kind', 'email', 'user_id', 'confirm_link']))
                    ->withErrors([$field => $message]);
            }

            return $this->refused($refusal);
        }

        return $this->done("{$recipient->email} recibirá «".self::KINDS[$recipient->kind].'».');
    }

    public function setActive(SetRecipientActiveRequest $request, SetNotificationRecipientActive $set, string $recipientId): RedirectResponse
    {
        Gate::authorize('administer');

        try {
            $recipient = $set->handle($recipientId, $request->wantsActive());
        } catch (DomainException $refusal) {
            return $this->refused($refusal);
        }

        return $this->done($recipient->active
            ? "{$recipient->email} vuelve a recibir «".self::KINDS[$recipient->kind].'».'
            : "{$recipient->email} ya no recibe «".self::KINDS[$recipient->kind].'».');
    }

    public function destroy(AdminWriteRequest $request, RemoveNotificationRecipient $remove, string $recipientId): RedirectResponse
    {
        Gate::authorize('administer');

        try {
            $removed = $remove->handle($recipientId);
        } catch (DomainException $refusal) {
            return $this->refused($refusal);
        }

        return $this->done("{$removed->email} se quitó de «".self::KINDS[$removed->kind].'». Los correos ya en cola se envían igual.');
    }

    private function done(string $message): RedirectResponse
    {
        return redirect()->route('admin.recipients.index')->with('status', $message);
    }

    private function refused(DomainException $refusal): RedirectResponse
    {
        return redirect()->route('admin.recipients.index')
            ->with('admin_error', self::REFUSALS[$refusal->getMessage()] ?? 'No se pudo completar la acción.');
    }
}
