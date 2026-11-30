<?php

namespace App\Enums;

enum PriorityTier: string
{
    case Inmediato = 'inmediato';
    case Corto = 'corto';
    case Mediano = 'mediano';

    public function label(): string
    {
        return match ($this) {
            self::Inmediato => 'Ejecutar inmediato',
            self::Corto => 'Corto plazo',
            self::Mediano => 'Mediano plazo',
        };
    }
}
