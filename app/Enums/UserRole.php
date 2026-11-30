<?php

namespace App\Enums;

/** Access role. What each role may do lives in TrackedAppPolicy and the `administer` gate. */
enum UserRole: string
{
    case Admin = 'admin';
    case Gerencia = 'gerencia';
    case Owner = 'owner';
    case Reader = 'reader';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrador',
            self::Gerencia => 'Gerencia',
            self::Owner => 'Responsable',
            self::Reader => 'Lector',
        };
    }
}
