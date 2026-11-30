<?php

namespace App\Mail\GestionIa;

use App\Models\OutboundEmail;

/**
 * The weekly count of the owner's pending tasks (kind gia_owner_tasks, G4b): how many are easy (level 1), how many are
 * pending in all, and a link to «Mis pendientes». Pure rendering from two numbers: it never sees a task, so no title,
 * step, why, office or id can reach the e-mail. The link and the logos are built here from APP_URL.
 */
final class OwnerTasksEmail
{
    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly string $subject,
        public readonly string $html,
        public readonly array $headers,
    ) {}

    public static function build(int $easy, int $pending, string $base): self
    {
        $easyText = $easy === 1 ? '1 fácil' : $easy.' fáciles';

        $html = view('emails.gestion-ia.owner-tasks', GiaMail::brand($base) + [
            'easy' => $easy,
            'pending' => $pending,
            'url' => GiaMail::url($base, 'gestion-ia.tasks.index'),
        ])->render();

        return new self(
            GiaMail::subject('Pendientes de la semana: '.$easyText.' de '.$pending),
            $html,
            ['X-Tracker-Kind' => OutboundEmail::KIND_GIA_OWNER_TASKS],
        );
    }
}
