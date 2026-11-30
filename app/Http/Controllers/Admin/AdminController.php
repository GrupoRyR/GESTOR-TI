<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\IdentityRequest;
use App\Models\InboundMessage;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Landing page of the administration area (Admin role only).
 */
class AdminController extends Controller
{
    public function index(): View
    {
        Gate::authorize('administer');

        return view('admin.index', [
            'pendingRequests' => IdentityRequest::query()->count(),
            'companiesWithoutTenant' => Company::query()->whereNull('tenant_id')->count(),
            'usersCount' => User::query()->count(),
            'failedDeliveries' => OutboundEmail::query()->where('status', OutboundEmail::STATUS_FAILED)->count(),
            'inboundWeek' => InboundMessage::query()->where('received_at', '>=', now()->subDays(7))->count(),
            // Kinds of e-mail with nobody to send them to.
            'kindsWithoutRecipients' => collect(RecipientController::KINDS)
                ->filter(fn (string $label, string $kind) => ! NotificationRecipient::activeFor($kind)->exists())
                ->count(),
        ]);
    }
}
