<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LogoutController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Purges the browser's cache and storage for this origin; the logout
        // form's data-logout hook also tells the service worker (header.js).
        // "cookies" is left out on purpose: it can reach sibling subdomains of
        // the registrable domain and sign users out of other apps. The session
        // is already invalidated server-side.
        return redirect()->route('login')->header('Clear-Site-Data', '"cache", "storage"');
    }
}
