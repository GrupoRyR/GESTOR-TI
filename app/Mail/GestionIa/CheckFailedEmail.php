<?php

namespace App\Mail\GestionIa;

use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\OutboundEmail;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;

/**
 * The "check failed" e-mail (kind gia_check_failed) for the owner: subject, HTML body and headers.
 *
 * Pure rendering: the app, the version, the check, its role, the reason, who verified (as a role, never a person) and
 * links to the correction (`apps.show#correccion-{id}`) and to the delivery (B2). The screenshot belongs to the correction
 * and is never attached, inlined or linked: nothing of it reaches the view.
 */
final class CheckFailedEmail
{
    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly string $subject,
        public readonly string $html,
        public readonly array $headers,
    ) {}

    public static function build(DeploymentCheck $check, Deployment $deployment, TrackedApp $app, string $base): self
    {
        $name = GiaMail::line($app->name);
        $version = GiaMail::line($deployment->version);
        $role = GiaMail::line($check->role?->name ?? ProjectRole::nameFromKey((string) $check->role_key));

        $html = view('emails.gestion-ia.check-failed', GiaMail::brand($base) + [
            'appName' => $name,
            'version' => $version,
            'check' => GiaMail::line($check->text),
            'role' => $role,
            'verifier' => self::verifier($check, $role),
            'reason' => GiaMail::block($check->failure_reason),
            'verifiedAt' => GiaMail::time($check->verified_at),
            'correctionUrl' => GiaMail::url($base, 'apps.show', ['app' => $app], 'correccion-'.$check->correction_id),
            'deliveryUrl' => GiaMail::url($base, 'gestion-ia.deployments.show', ['deploymentId' => $deployment->getKey()]),
        ])->render();

        return new self(
            GiaMail::subject('Prueba fallida en '.$name.' · '.$version),
            $html,
            GiaMail::headers(OutboundEmail::KIND_GIA_CHECK_FAILED, (string) $app->code),
        );
    }

    /** Who verified, as a role: the member's role, or «Administrador» when a Tracker admin did it without one. */
    private static function verifier(DeploymentCheck $check, string $checkRole): string
    {
        if ($check->verified_by_member_id !== null) {
            $member = ProjectRoleMember::query()->with('role')->find($check->verified_by_member_id);

            return GiaMail::line($member?->role?->name ?? $checkRole);
        }

        return $check->verified_by !== null ? 'Administrador de Gestión TI' : $checkRole;
    }
}
