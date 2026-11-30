<?php

namespace App\Support\GestionIa;

use RuntimeException;

/** The delivery id already exists in the app with a different record (API 409 `reference_conflict`). */
final class DeploymentConflict extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('That delivery id already exists with a different record.');
    }
}
