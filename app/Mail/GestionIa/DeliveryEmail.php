<?php

namespace App\Mail\GestionIa;

use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\OutboundEmail;
use App\Models\ProjectRole;
use App\Models\TrackedApp;
use Illuminate\Support\Collection;

/**
 * The "new delivery" e-mail (kind gia_delivery) for one audience: subject, HTML body and headers.
 *
 * Pure rendering, like NewAppEmail: it reads the models and sends nothing. Every record text goes to the view as plain
 * text and is printed with {{ }}; only the links and the two logos, built here from APP_URL, go into an href or src.
 *
 * - Owner: everything, every check with its role, and a link to the delivery (B2). A rolled-back delivery has no checks.
 * - Area: what changed and only the reader's checks, with a link to the app's panel.
 * - TI: the area content plus the technical report.
 */
final class DeliveryEmail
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
     * @param  Collection<int, DeploymentCheck>  $checks  the checks this reader sees (every check for the owner)
     */
    public static function build(Deployment $deployment, TrackedApp $app, string $audience, Collection $checks, string $base): self
    {
        $owner = $audience === GiaAudience::OWNER;
        $rolledBack = $deployment->isRolledBack();
        $name = GiaMail::line($app->name);
        $version = GiaMail::line($deployment->version);
        $changes = GiaMail::block($deployment->changes);

        $html = view('emails.gestion-ia.delivery', GiaMail::brand($base) + [
            'owner' => $owner,
            'rolledBack' => $rolledBack,
            'appName' => $name,
            'version' => $version,
            'previous' => GiaMail::line($deployment->previous_version),
            'deployedAt' => GiaMail::time($deployment->deployed_at),
            'summary' => GiaMail::line($deployment->summary),
            // An area reader gets what changed in plain words; when the record has none, its one-line summary.
            'changes' => $changes !== '' || $owner ? $changes : GiaMail::line($deployment->summary),
            'qaBefore' => self::qa($deployment->qa_before),
            'qaAfter' => self::qa($deployment->qa_after),
            'report' => $owner || $audience === GiaAudience::TI ? GiaMail::block($deployment->technical_report) : '',
            'checks' => $checks->map(fn (DeploymentCheck $check) => [
                'text' => GiaMail::line($check->text),
                'role' => GiaMail::line($check->role?->name ?? ProjectRole::nameFromKey((string) $check->role_key)),
            ])->values()->all(),
            'url' => $owner
                ? GiaMail::url($base, 'gestion-ia.deployments.show', ['deploymentId' => $deployment->getKey()])
                : GiaMail::url($base, 'gestion-ia.panel.show', ['app' => $app]),
        ])->render();

        $subject = $rolledBack ? 'Vuelta atrás en '.$name.' · '.$version : 'Nueva entrega de '.$name.' · '.$version;

        return new self(
            GiaMail::subject($subject),
            $html,
            GiaMail::headers(OutboundEmail::KIND_GIA_DELIVERY, (string) $app->code),
        );
    }

    /**
     * A QA map as one line: «tests: ok · ci: ok».
     */
    private static function qa(mixed $map): string
    {
        if (! is_array($map) || $map === []) {
            return '';
        }

        $parts = [];
        foreach ($map as $key => $value) {
            $parts[] = GiaMail::line((string) $key).': '.GiaMail::line(is_scalar($value) ? (string) $value : '');
        }

        return implode(' · ', $parts);
    }
}
