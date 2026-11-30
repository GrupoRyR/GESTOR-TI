<?php

namespace App\Mail\GestionIa;

use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use Illuminate\Support\Collection;

/**
 * The 24 h reminder (kind gia_reminder) for one person: the checks of a delivery still waiting on them, with a link to the
 * app's panel. Pure rendering: check texts go to the view as plain text and are printed with {{ }}; only the link and the
 * logos, built here from APP_URL, go into an href or src. No person's name or e-mail.
 */
final class ReminderEmail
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
     * @param  Collection<int, DeploymentCheck>  $checks  only this reader's late checks
     */
    public static function build(Deployment $deployment, TrackedApp $app, Collection $checks, string $base): self
    {
        $name = GiaMail::line($app->name);
        $version = GiaMail::line($deployment->version);

        $html = view('emails.gestion-ia.reminder', GiaMail::brand($base) + [
            'appName' => $name,
            'version' => $version,
            'receivedAt' => GiaMail::time($deployment->created_at),
            'checks' => $checks->map(fn (DeploymentCheck $check) => GiaMail::line($check->text))->values()->all(),
            'url' => GiaMail::url($base, 'gestion-ia.panel.show', ['app' => $app]),
        ])->render();

        return new self(
            GiaMail::subject('Pruebas por verificar en '.$name.' · '.$version),
            $html,
            GiaMail::headers(OutboundEmail::KIND_GIA_REMINDER, (string) $app->code),
        );
    }
}
