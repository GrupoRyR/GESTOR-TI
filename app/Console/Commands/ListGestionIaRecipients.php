<?php

namespace App\Console\Commands;

use App\Mail\GestionIa\GiaAudience;
use App\Models\ProjectRole;
use App\Models\TrackedApp;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Read-only: who would get each Gestión IA notice of one app, from the same sources the notifiers use (GiaAudience):
 * the admins, the members of the app's roles and «the requester» of each request. Unacceptable addresses are left out,
 * as the notifiers do. It writes and sends nothing.
 */
#[Signature('gestion-ia:recipients {app : App code, e.g. APP-05}')]
#[Description('List who would receive each Gestión IA e-mail notice of an app (read-only)')]
class ListGestionIaRecipients extends Command
{
    public function handle(): int
    {
        $code = (string) $this->argument('app');
        $app = TrackedApp::query()->where('code', $code)->first();

        if ($app === null) {
            $this->error("No app with code \"{$code}\".");

            return self::FAILURE;
        }

        $rows = [];
        foreach (GiaAudience::owners() as $email) {
            $rows[] = ['gia_delivery, gia_check_failed, gia_escalation, gia_request (por_autorizar), gia_bridge_silent (hub heartbeat, every app)', 'Owner (admins)', $email];
        }

        $roles = ProjectRole::query()->where('app_id', $app->getKey())->orderBy('name')->get();
        foreach ($roles as $role) {
            $members = array_keys(GiaAudience::membersOf([(int) $role->getKey()]));
            $ti = $role->key === GiaAudience::TI_ROLE_KEY;

            foreach ($members as $email) {
                $rows[] = $ti
                    ? ['gia_delivery (always, with the technical report), gia_reminder', 'TI: '.$role->name, $email]
                    : ['gia_delivery, gia_reminder (when the role has checks)', 'Area: '.$role->name, $email];
            }
            if ($role->is_approver) {
                foreach ($members as $email) {
                    $rows[] = ['gia_request (por_aprobar)', 'Approver: '.$role->name, $email];
                }
            }
        }

        $rows[] = ['gia_request (con_preguntas, rechazada, desplegada, verificada), gia_reminder of a request check', 'Requester', 'the requester of each request'];

        $this->line('Gestión IA notices of '.$app->code.' and who would receive them:');
        $this->table(['Notices', 'Audience', 'E-mail'], $rows);
        $this->line('One e-mail per person per notice. For a delivery an admin gets only the owner version (owner > TI > area); an area role');
        $this->line('gets it only when it has checks and is in the delivery\'s audiences (every role with checks when audiences is empty).');

        return self::SUCCESS;
    }
}
