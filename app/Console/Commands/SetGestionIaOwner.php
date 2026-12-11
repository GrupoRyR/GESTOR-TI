<?php

namespace App\Console\Commands;

use App\Actions\ChangeSetting;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Settings;
use DomainException;
use Illuminate\Console\Command;

/**
 * Marks the ONE Tracker account that owns Gestión IA's «Mis pendientes» (G4b), or clears the mark.
 *
 * - The account is found by its e-mail (trimmed, any case) and must be an Admin; an unknown e-mail or another role is
 *   refused and nothing changes.
 * - The mark is one settings row (Settings::GESTION_IA_OWNER = the user id): a new owner replaces the previous one.
 * - Written through ChangeSetting from the console channel, so every change is a `setting_changed` audit entry with the
 *   user id before and after. Setting the same owner again, or clearing when there is none, writes nothing.
 * - Prints one result line with the user id only.
 */
class SetGestionIaOwner extends Command
{
    protected $signature = 'gestion-ia:owner
        {email? : E-mail of the Admin account that owns «Mis pendientes»}
        {--clear : Remove the owner: nobody sees «Mis pendientes»}';

    protected $description = 'Mark the one Admin account that owns Gestión IA «Mis pendientes», or clear the mark';

    public function handle(ChangeSetting $change): int
    {
        $email = trim((string) $this->argument('email'));

        if ($this->option('clear')) {
            if ($email !== '') {
                $this->components->error('Use either an e-mail or --clear, not both.');

                return self::FAILURE;
            }

            return $this->write($change, null, 'Gestión IA owner cleared: nobody sees «Mis pendientes».');
        }

        if ($email === '') {
            $this->components->error('Name the e-mail of an Admin account, or use --clear.');

            return self::FAILURE;
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first();

        if ($user === null) {
            $this->components->error('There is no Gestión TI account with that e-mail.');

            return self::FAILURE;
        }

        if (! $user->isAdmin()) {
            $this->components->error("User {$user->id} is not an Admin: only an Admin can own «Mis pendientes».");

            return self::FAILURE;
        }

        return $this->write($change, (string) $user->id, "Gestión IA owner set: user {$user->id}.");
    }

    private function write(ChangeSetting $change, ?string $value, string $done): int
    {
        try {
            AuditContext::using(AuditContext::CONSOLE, null, fn () => $change->handle(Settings::GESTION_IA_OWNER, $value));
        } catch (DomainException $e) {
            $this->components->error("The owner was not changed ({$e->getMessage()}). Try again.");

            return self::FAILURE;
        }

        $this->line($done);

        return self::SUCCESS;
    }
}
