<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateGestionIaToken;
use App\Models\GestionIaToken;
use App\Support\GestionIa\BridgeChanges;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The hub's cheap «anything new?» route (contract 1.5, docs/gestion-ia-api.md), behind the bridge token with its own
 * limit (AuthenticateGestionIaToken:bridge,changes). Answers `{cursor, reset, changes}` (BridgeChanges): counts and the
 * cursor only. `ETag` is the quoted cursor; an `If-None-Match` that matches it gets `304` with no body, unless the answer is a
 * reset. No session, no
 * write except the token's use times.
 *
 * Every call, a `304` included, is the hub's heartbeat: the token's `changes_seen_at` (at most once a minute), which
 * BridgeSilenceNotifier watches to e-mail the owners when the hub stops calling.
 */
class GestionIaBridgeChangesController extends Controller
{
    public function show(Request $request): Response
    {
        $token = $request->attributes->get(AuthenticateGestionIaToken::TOKEN_ATTRIBUTE);
        abort_unless($token instanceof GestionIaToken, 401);
        $token->touchChanges();

        $answer = BridgeChanges::since($request->query('after'));

        $response = response()->json($answer)
            ->setEtag($answer['cursor'])
            ->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');

        // 304 without a body when the hub's If-None-Match is the current cursor. Never for a reset: the hub must see
        // `reset: true` and run every bridge once, even when the ETag it holds happens to be the current cursor.
        if (! $answer['reset']) {
            $response->isNotModified($request);
        }

        return $response;
    }
}
