<?php

namespace App\Auth\Microsoft;

/**
 * One authorization-code request: the URL to send the browser to and the
 * secrets that must come back with the callback (kept in the session).
 */
final readonly class AuthorizationRequest
{
    public function __construct(
        public string $url,
        public string $state,
        public string $nonce,
        public string $codeVerifier,
    ) {}
}
