<?php

namespace App\Actions;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Audit\AuditRecorder;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates a user, from `users:create-admin` and from the users screen. The rules in one place:
 *
 * - the name is trimmed and not empty; the e-mail is trimmed, lower-cased, a valid address and at most
 *   MAX_EMAIL characters (the length the outbox accepts); an e-mail that exists is refused, ignoring case;
 * - the role is a UserRole chosen by the caller and assigned by property, never mass assignment, and never
 *   read from an identity claim;
 * - no password: sign-in is Microsoft only, so `users.password` stays NULL (the column is nullable);
 * - no company: `users.company_id` follows the identity used to sign in (IdentityResolver sets it on every
 *   sign-in), so setting it here would be overwritten.
 *
 * The creation is recorded in the audit log (no app) in the same transaction. Refusals are DomainExceptions
 * whose message is one of the constants below.
 *
 * Lock order of the administration actions: identity requests, then all companies by id, then users and identities (see AdminAccess).
 * This action only inserts, so it takes no locks.
 */
final class CreateUser
{
    public const INVALID_NAME = 'invalid_name';

    public const INVALID_EMAIL = 'invalid_email';

    public const EMAIL_TAKEN = 'email_taken';

    /** The longest e-mail accepted; the outbox refuses recipients longer than this. */
    public const MAX_EMAIL = 190;

    /** Longest display name (the column is a varchar(255)). */
    public const MAX_NAME = 255;

    /**
     * @throws DomainException
     */
    public function handle(string $name, string $email, UserRole $role): User
    {
        $name = trim($name);
        $email = Str::lower(trim($email));

        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            throw new DomainException(self::INVALID_NAME);
        }

        if (mb_strlen($email) > self::MAX_EMAIL || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException(self::INVALID_EMAIL);
        }

        try {
            return DB::transaction(function () use ($name, $email, $role): User {
                // Ignoring case also for rows written before e-mails were lower-cased.
                if (User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
                    throw new DomainException(self::EMAIL_TAKEN);
                }

                $user = new User(['name' => $name, 'email' => $email]);
                $user->role = $role;
                $user->save();

                AuditRecorder::record($user, null, 'user_created', [], [
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $role->value,
                ]);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainException(self::EMAIL_TAKEN);
        }
    }
}
