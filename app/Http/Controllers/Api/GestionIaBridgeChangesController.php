<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\GestionIa\BridgeChanges;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The hub's cheap «anything new?» route (contract 1.5, docs/gestion-ia-api.md), behind the bridge token with its own
 * limit (AuthenticateGestionIaToken:bridge,changes). Answers `{cursor, reset, changes}` (BridgeChanges): counts and the
 * cursor only. `ETag` is the quoted cursor; an `If-None-Match` that matches it gets `304` with no body. No session, no
 * write except the token's use times.
 */
class GestionIaBridgeChangesController extends Controller
{
    public function show(Request $request): Response
    {
        $answer = BridgeChanges::since($request->query('after'));

        $response = response()->json($answer)
            ->setEtag($answer['cursor'])
            ->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');

        // 304 without a body when the hub's If-None-Match is the current cursor.
        $response->isNotModified($request);

        return $response;
    }
}
