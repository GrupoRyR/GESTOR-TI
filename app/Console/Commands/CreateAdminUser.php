<?php

namespace App\Console\Commands;

use App\Actions\ChangeUserRole;
use App\Actions\CreateUser;
use App\Enums\UserRole;
use App\Models\User;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Bootstrap path before any admin can use the screens: creates (or promotes) the first administrator. The users
 * screen creates users and changes roles through the same actions (CreateUser, ChangeUserRole), which hold the
 * rules and record the audit entry (channel console, no actor).
 */
#[Signature('users:create-admin {name : Display name} {email : E-mail address of the user}')]
#[Description('Create an administrator user (idempotent by e-mail)')]
class CreateAdminUser extends Command
{
    public function handle(CreateUser $create, ChangeUserRole $changeRole): int
    {
        $name = trim((string) $this->argument('name'));
        $email = Str::lower(trim((string) $this->argument('email')));

        if ($name === '') {
            $this->error('The name cannot be empty.');

            return self::FAILURE;
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("\"{$email}\" is not a valid e-mail address.");

            return self::FAILURE;
        }

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            try {
                $create->handle($name, $email, UserRole::Admin);
            } catch (DomainException $refusal) {
                $this->error(match ($refusal->getMessage()) {
                    CreateUser::INVALID_NAME => 'The name is too long.',
                    CreateUser::INVALID_EMAIL => "\"{$email}\" is not a valid e-mail address.",
                    default => "A user with e-mail \"{$email}\" was created at the same time. Run the command again.",
                });

                return self::FAILURE;
            }

            $this->info("Administrator {$email} created. They can now sign in with Microsoft; approve the pending identities with identities:approve.");

            return self::SUCCESS;
        }

        if ($user->role === UserRole::Admin) {
            $this->info("{$email} is already an administrator.");

            return self::SUCCESS;
        }

        try {
            $changeRole->handle($user, UserRole::Admin);
        } catch (DomainException) {
            $this->error("{$email} was removed at the same time. Run the command again.");

            return self::FAILURE;
        }

        $this->warn("{$email} already existed and was promoted to administrator.");

        return self::SUCCESS;
    }
}
