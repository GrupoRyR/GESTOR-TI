<?php

namespace App\Support\GestionIa;

use App\Models\Deployment;
use App\Models\DeploymentCheck;

/**
 * The Spanish words the Gestión IA screens show for stored values. Every state carries a word (never a color alone):
 * the tone only picks the pill tint (`good`, `warn`, `crit` or none).
 */
final class Labels
{
    /** Known QA keys of the deployment record; any other key is shown as written, first letter up. */
    private const QA = [
        'tests' => 'Pruebas',
        'ci' => 'CI',
        'security' => 'Seguridad',
        'smoke' => 'Humo',
        'sap_compare' => 'Comparación SAP',
    ];

    public static function qaName(string $key): string
    {
        return self::QA[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    /** @return array{0: string, 1: string} text and tone */
    public static function qaValue(string $value): array
    {
        return match ($value) {
            'ok' => ['bien', 'good'],
            'fail' => ['falló', 'crit'],
            default => ['no aplica', ''],
        };
    }

    /** @return array{0: string, 1: string} the delivery's result pill */
    public static function result(Deployment $deployment): array
    {
        if ($deployment->isRolledBack()) {
            return ['Vuelta atrás', 'crit'];
        }

        return $deployment->isClosed() ? ['Cerrada', 'good'] : ['Desplegada bien', 'good'];
    }

    /** @return array{0: string, 1: string} a check's status pill */
    public static function check(DeploymentCheck $check, Deployment $deployment): array
    {
        return match ($check->status) {
            DeploymentCheck::STATUS_PASSED => ['Funciona', 'good'],
            DeploymentCheck::STATUS_FAILED => ['No funciona', 'crit'],
            default => self::pending($check, $deployment),
        };
    }

    /** @return array{0: string, 1: string} */
    private static function pending(DeploymentCheck $check, Deployment $deployment): array
    {
        $hours = (int) floor(($check->created_at ?? now())->diffInHours(now(), true));

        if (! $deployment->isClosed() && $hours >= Deployment::STALE_HOURS) {
            return ['Sin verificar hace '.$hours.' h', 'warn'];
        }

        return ['Por verificar', ''];
    }
}
