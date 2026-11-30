<?php

namespace App\Enums;

enum AppStatus: string
{
    case Pendiente = 'pendiente';
    case EnDesarrollo = 'en_desarrollo';
    case EnPruebas = 'en_pruebas';
    case Produccion = 'produccion';

    public function label(): string
    {
        return match ($this) {
            self::Pendiente => 'Pendiente',
            self::EnDesarrollo => 'En desarrollo',
            self::EnPruebas => 'En pruebas',
            self::Produccion => 'Producción',
        };
    }

    /**
     * Statuses counted as "in construction" in the KPIs.
     *
     * @return list<self>
     */
    public static function inConstruction(): array
    {
        return [self::EnDesarrollo, self::EnPruebas];
    }
}
