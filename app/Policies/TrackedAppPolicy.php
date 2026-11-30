<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\TrackedApp;
use App\Models\User;

/**
 * Who may do what with an app. The role always comes from the users table
 * (never from request input or identity claims); a user without a role gets
 * nothing. Priority is set by Admin and Gerencia only.
 */
class TrackedAppPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(UserRole::Admin, UserRole::Gerencia, UserRole::Owner, UserRole::Reader);
    }

    public function view(User $user, TrackedApp $app): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasRole(UserRole::Admin, UserRole::Gerencia);
    }

    /**
     * Every field except priority_rank, priority_tier and owner_user_id.
     * A user with the Owner role may edit only the apps assigned to them.
     */
    public function update(User $user, TrackedApp $app): bool
    {
        if ($user->hasRole(UserRole::Admin, UserRole::Gerencia)) {
            return true;
        }

        return $user->hasRole(UserRole::Owner)
            && $user->getKey() !== null
            && $app->owner_user_id !== null
            && (int) $app->owner_user_id === (int) $user->getKey();
    }

    public function delete(User $user, TrackedApp $app): bool
    {
        return $user->isAdmin();
    }

    /** priority_rank and priority_tier. Written only by App\Actions\SetAppPriority. */
    public function setPriority(User $user, TrackedApp $app): bool
    {
        return $user->hasRole(UserRole::Admin, UserRole::Gerencia);
    }

    /** owner_user_id. */
    public function assignOwner(User $user, TrackedApp $app): bool
    {
        return $user->isAdmin();
    }

    public function comment(User $user, TrackedApp $app): bool
    {
        return $this->viewAny($user);
    }
}
