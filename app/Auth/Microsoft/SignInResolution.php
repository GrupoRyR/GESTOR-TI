<?php

namespace App\Auth\Microsoft;

use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\User;

/**
 * Outcome of resolving verified claims: signed in as a user, waiting for an
 * admin to link the identity, or coming from a tenant that is not allowed.
 */
final readonly class SignInResolution
{
    private function __construct(
        public string $outcome,
        public ?User $user = null,
        public ?IdentityRequest $request = null,
        public ?Identity $identity = null,
    ) {}

    public static function signedIn(User $user, Identity $identity): self
    {
        return new self('signed_in', user: $user, identity: $identity);
    }

    public static function pending(IdentityRequest $request): self
    {
        return new self('pending', request: $request);
    }

    public static function unknownTenant(): self
    {
        return new self('unknown_tenant');
    }
}
