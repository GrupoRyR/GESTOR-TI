<?php

namespace App\Console\Commands;

use App\Actions\LinkIdentity;
use App\Models\IdentityRequest;
use App\Models\User;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Links a pending Microsoft identity to a user, from the terminal. The admin screen does the same through
 * the same action (App\Actions\LinkIdentity), which holds the rules. Never matches anything by e-mail on its
 * own; the operator names the user.
 */
#[Signature('identities:approve {request_id : Id of the pending identity request} {user_email : E-mail of the user to link it to}')]
#[Description('Link a pending identity request to an existing user')]
class ApproveIdentityRequest extends Command
{
    public function handle(LinkIdentity $link): int
    {
        $email = Str::lower(trim((string) $this->argument('user_email')));
        $requestId = $this->argument('request_id');

        // The request is reported first when both are wrong, as it always was.
        if (IdentityRequest::query()->find($requestId) === null) {
            return $this->refuse('Identity request #'.$requestId.' does not exist.');
        }

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            return $this->refuse("No user with e-mail \"{$email}\". Create it first (users:create-admin for an admin).");
        }

        try {
            $request = $link->handle($requestId, $user);
        } catch (DomainException $refusal) {
            return $this->refuse(match ($refusal->getMessage()) {
                LinkIdentity::REQUEST_GONE => 'Identity request #'.$requestId.' does not exist.',
                LinkIdentity::OWNED_BY_OTHER => 'That Microsoft identity already belongs to another user.',
                LinkIdentity::STALE_TENANT => 'The tenant of that request is no longer assigned to its company, so the identity could not sign in. Reject the request; the person creates a new one the next time they sign in.',
                default => 'That Microsoft identity was linked by someone else at the same time. Try again.',
            });
        }

        $this->info("Identity {$request->email} linked to {$user->email}.");

        return self::SUCCESS;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
