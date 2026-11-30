<?php

namespace App\Support\GestionIa;

use App\Models\User;
use App\Support\Settings;

/**
 * The one Tracker account that owns Gestión IA's «Mis pendientes» (G4b): the hub's manual to-dos for the user.
 *
 * - Stored as a user id in the `settings` table (key Settings::GESTION_IA_OWNER), so there is at most one owner; no
 *   address lives in the repo or in config. `php artisan gestion-ia:owner` sets or clears it, audited.
 * - Read on every call, never cached: clearing the owner, or demoting them from Admin, takes effect on the next request.
 * - A read that fails, or a stored value that is not a user id, is the same as no owner: nobody sees the screen.
 */
final class Owner
{
    public static function id(): ?int
    {
        $value = Settings::get(Settings::GESTION_IA_OWNER);

        return $value === null ? null : (int) $value;
    }

    /** True only for the stored owner while they are still an Admin (the gate `own-gestion-ia-tasks`). */
    public static function is(User $user): bool
    {
        if (! $user->isAdmin()) {
            return false;
        }

        $id = self::id();

        return $id !== null && $id === (int) $user->getKey();
    }
}
