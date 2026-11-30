<?php

namespace App\Auth\Microsoft;

/**
 * The verified claims this app uses from an id_token. Tenant and object ids
 * are lower-cased GUIDs; the e-mail is lower-cased.
 */
final readonly class MicrosoftClaims
{
    public function __construct(
        public string $tenantId,
        public string $objectId,
        public string $name,
        public string $email,
    ) {}
}
