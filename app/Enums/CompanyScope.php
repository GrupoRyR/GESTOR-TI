<?php

namespace App\Enums;

/** Which company an app serves. */
enum CompanyScope: string
{
    case Sgx = 'sgx';
    case Sdc = 'sdc';
    case Grupo = 'grupo';

    public function label(): string
    {
        return match ($this) {
            self::Sgx => 'SGX',
            self::Sdc => 'SDC',
            self::Grupo => 'Ambas empresas',
        };
    }
}
