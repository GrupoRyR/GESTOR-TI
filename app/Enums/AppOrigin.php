<?php

namespace App\Enums;

/** Who proposed or builds the app: the IT team or Claude. */
enum AppOrigin: string
{
    case Ti = 'ti';
    case Claude = 'claude';

    public function label(): string
    {
        return match ($this) {
            self::Ti => 'TI',
            self::Claude => 'Claude',
        };
    }
}
