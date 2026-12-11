<?php

namespace App\Mail\GestionIa;

use App\Models\OutboundEmail;
use Carbon\CarbonInterface;

/**
 * The heartbeat notice for the owners (contract 1.5): the hub stopped calling `GET /bridge/changes` since a time. Pure
 * rendering from that time: no token, no request, no name, no secret. Kind gia_bridge_silent, its own: it is never
 * counted or listed with the 48 h escalations (gia_escalation).
 */
final class BridgeSilenceEmail
{
    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly string $subject,
        public readonly string $html,
        public readonly array $headers,
    ) {}

    public static function build(CarbonInterface $lastCall, int $minutes, string $base): self
    {
        $html = view('emails.gestion-ia.bridge-silent', GiaMail::brand($base) + [
            'since' => GiaMail::time($lastCall),
            'minutes' => $minutes,
        ])->render();

        return new self(
            GiaMail::subject('Gestión IA: el centro dejó de consultar Gestión TI'),
            $html,
            ['X-Tracker-Kind' => OutboundEmail::KIND_GIA_BRIDGE_SILENT],
        );
    }
}
