<?php

namespace App\Mail\GestionIa;

use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\OutboundEmail;
use App\Models\ProjectRole;
use App\Models\TrackedApp;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The 48 h escalation (kind gia_escalation) for the owner: the checks of a delivery still pending, each with its role and
 * how long it has waited since its receipt or its last reset (the chip shows the longest wait), with a link to the
 * delivery (B2). Pure rendering, like DeliveryEmail; roles only, never people.
 */
final class EscalationEmail
{
    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly string $subject,
        public readonly string $html,
        public readonly array $headers,
    ) {}

    /**
     * @param  Collection<int, DeploymentCheck>  $checks  the late checks
     * @param  array<int, CarbonInterface>  $since  when each check started being late, by check id
     */
    public static function build(Deployment $deployment, TrackedApp $app, Collection $checks, array $since, CarbonInterface $now, string $base): self
    {
        $name = GiaMail::line($app->name);
        $version = GiaMail::line($deployment->version);
        $hoursOf = fn (DeploymentCheck $check): int => intdiv(max(0, $now->getTimestamp() - ($since[$check->getKey()] ?? $now)->getTimestamp()), 3600);

        $html = view('emails.gestion-ia.escalation', GiaMail::brand($base) + [
            'appName' => $name,
            'version' => $version,
            'receivedAt' => GiaMail::time($deployment->created_at),
            'hours' => (int) $checks->map($hoursOf)->max(),
            'checks' => $checks->map(fn (DeploymentCheck $check) => [
                'text' => GiaMail::line($check->text),
                'hours' => $hoursOf($check),
                'role' => GiaMail::line($check->role?->name ?? ProjectRole::nameFromKey((string) $check->role_key)),
            ])->values()->all(),
            'url' => GiaMail::url($base, 'gestion-ia.deployments.show', ['deploymentId' => $deployment->getKey()]),
        ])->render();

        return new self(
            GiaMail::subject('Pruebas sin verificar en '.$name.' · '.$version),
            $html,
            GiaMail::headers(OutboundEmail::KIND_GIA_ESCALATION, (string) $app->code),
        );
    }
}
