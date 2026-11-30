<?php

namespace App\Support\GestionIa;

use App\Models\ProjectRole;
use RuntimeException;

/** The record names roles that would take the app over ProjectRole::MAX_PER_APP (API 422 `too_many_roles`). */
final class TooManyRoles extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The app would have more than '.ProjectRole::MAX_PER_APP.' roles.');
    }
}
