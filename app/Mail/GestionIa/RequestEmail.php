<?php

namespace App\Mail\GestionIa;

use App\Models\AppRequest;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;

/**
 * A request notice (kind gia_request) for the state the request just reached: subject, HTML body and headers.
 *
 * - `por_aprobar` (the app's approvers): what is asked and the requester's ROLE, with a link to the approvals page.
 * - `por_autorizar` (the owner): the same plus the risk class, with a link to B3. The e-mail says that authorizing needs
 *   signing in and tapping «Autorizar»; the link only opens the request.
 * - `con_preguntas`, `rechazada`, `desplegada`, `verificada` (the requester): the question, the reason, «go verify» or
 *   «verified», with a link to their request in the panel.
 *
 * Pure rendering: request texts go to the view as plain text and are printed with {{ }}; only the link and the logos,
 * built here from APP_URL, go into an href or src. No person's name or e-mail, only roles.
 */
final class RequestEmail
{
    /** The states that e-mail someone, and who. */
    public const APPROVERS = [AppRequest::STATUS_TO_APPROVE];

    public const OWNER = [AppRequest::STATUS_TO_AUTHORIZE];

    public const REQUESTER = [
        AppRequest::STATUS_QUESTIONS,
        AppRequest::STATUS_REJECTED,
        AppRequest::STATUS_DEPLOYED,
        AppRequest::STATUS_VERIFIED,
    ];

    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly string $subject,
        public readonly string $html,
        public readonly array $headers,
    ) {}

    /**
     * @param  string|null  $question  the coordinator's latest question (`con_preguntas`); the caller reads it, so a
     *                                 preview can pass an invented one and never touch the database
     * @param  string|null  $version  the version of the delivery that shipped the request (`desplegada`)
     */
    public static function build(AppRequest $request, TrackedApp $app, string $base, ?string $question = null, ?string $version = null): self
    {
        $status = (string) $request->status;
        $appName = GiaMail::line($app->name);
        $ref = GiaMail::line($request->ref);
        $noun = $request->kind === AppRequest::KIND_IMPROVEMENT ? 'mejora' : 'solicitud';
        $title = GiaMail::line($request->title);

        $data = match ($status) {
            AppRequest::STATUS_TO_APPROVE => [
                'subject' => ucfirst($noun).' por aprobar en '.$appName.' · '.$ref,
                'headline' => ucfirst($noun).' por aprobar',
                'intro' => 'Hay una '.$noun.' de '.$appName.' que espera tu aprobación.',
                'rows' => self::about($request, $ref),
                'blocks' => self::asked($request),
                'note' => 'Para aprobarla o rechazarla, abre «Por aprobar» en el panel de la app.',
                'url' => GiaMail::url($base, 'gestion-ia.panel.approvals.index', ['app' => $app]),
                'button' => 'Ver por aprobar',
                'reply' => 'Recibes este aviso porque apruebas las solicitudes de '.$appName.'.',
            ],
            AppRequest::STATUS_TO_AUTHORIZE => [
                'subject' => ucfirst($noun).' por autorizar en '.$appName.' · '.$ref,
                'headline' => ucfirst($noun).' por autorizar',
                'intro' => 'El coordinador clasificó una '.$noun.' de '.$appName.' como de riesgo alto. Necesita tu autorización.',
                'rows' => [...self::about($request, $ref), ['Riesgo', 'alto'.($request->riskClassLabel() === null ? '' : ' · '.GiaMail::line($request->riskClassLabel()))]],
                'blocks' => self::asked($request),
                'note' => 'Para autorizarla, inicia sesión en Gestión TI y toca «Autorizar» en la solicitud. Este enlace solo la abre: no autoriza nada.',
                'url' => GiaMail::url($base, 'gestion-ia.requests.show', ['requestId' => $request->getKey()]),
                'button' => 'Ver la solicitud',
                'reply' => 'Recibes este aviso porque administras las entregas de Gestión IA.',
            ],
            AppRequest::STATUS_QUESTIONS => [
                'subject' => 'Preguntas sobre tu '.$noun.' '.$ref.' · '.$appName,
                'headline' => 'Tienes preguntas por responder',
                'intro' => 'El coordinador tiene preguntas sobre tu '.$noun.' «'.$title.'» de '.$appName.'. Respóndelas en el panel para que siga su curso.',
                'rows' => [['Referencia', $ref]],
                'blocks' => [['La pregunta', GiaMail::block($question)]],
                'note' => '',
                'url' => self::panel($base, $app, $request),
                'button' => 'Responder',
                'reply' => self::requesterReply($appName),
            ],
            AppRequest::STATUS_REJECTED => [
                'subject' => 'Tu '.$noun.' '.$ref.' de '.$appName.' fue rechazada',
                'headline' => 'Tu '.$noun.' fue rechazada',
                'intro' => 'Tu '.$noun.' «'.$title.'» de '.$appName.' no seguirá adelante.',
                'rows' => [['Referencia', $ref]],
                'blocks' => [['Motivo', GiaMail::block($request->rejection_reason)]],
                'note' => '',
                'url' => self::panel($base, $app, $request),
                'button' => 'Ver tu '.$noun,
                'reply' => self::requesterReply($appName),
            ],
            AppRequest::STATUS_DEPLOYED => [
                'subject' => 'Tu '.$noun.' '.$ref.' ya está en '.$appName.': pruébala',
                'headline' => 'Tu '.$noun.' ya está en la app',
                'intro' => 'Tu '.$noun.' «'.$title.'» ya está en '.$appName.'. Pruébala y marca en el panel si quedó como la pediste.',
                'rows' => array_values(array_filter([['Referencia', $ref], ['Versión', GiaMail::line((string) $version)]], fn (array $row) => $row[1] !== '')),
                'blocks' => [],
                'note' => '',
                'url' => self::panel($base, $app, $request),
                'button' => 'Probar y verificar',
                'reply' => self::requesterReply($appName),
            ],
            AppRequest::STATUS_VERIFIED => [
                'subject' => 'Tu '.$noun.' '.$ref.' de '.$appName.' quedó verificada',
                'headline' => 'Tu '.$noun.' quedó verificada',
                'intro' => 'Confirmaste que tu '.$noun.' «'.$title.'» funciona en '.$appName.'. Gracias.',
                'rows' => [['Referencia', $ref]],
                'blocks' => [],
                'note' => '',
                'url' => self::panel($base, $app, $request),
                'button' => 'Ver tu '.$noun,
                'reply' => self::requesterReply($appName),
            ],
            default => throw new \InvalidArgumentException('No notice for this state.'),
        };

        $html = view('emails.gestion-ia.request', GiaMail::brand($base) + [
            'headline' => $data['headline'],
            'intro' => $data['intro'],
            'chip' => $request->statusLabel(),
            'rows' => $data['rows'],
            'blocks' => array_values(array_filter($data['blocks'], fn (array $block) => $block[1] !== '')),
            'note' => $data['note'],
            'url' => $data['url'],
            'button' => $data['button'],
            'reply' => $data['reply'],
            'preheader' => $appName.' · '.$ref,
        ])->render();

        return new self(
            GiaMail::subject($data['subject']),
            $html,
            GiaMail::headers(OutboundEmail::KIND_GIA_REQUEST, (string) $app->code),
        );
    }

    /**
     * What the approver and the owner read about the request: its ref, kind, title and the requester's role (never name).
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function about(AppRequest $request, string $ref): array
    {
        $role = $request->requesterRole?->name;

        return array_values(array_filter([
            ['Referencia', $ref],
            ['Tipo', $request->kind === AppRequest::KIND_IMPROVEMENT ? 'Mejora' : 'Solicitud'],
            ['Título', GiaMail::line($request->title)],
            ['Pedida por', $role === null ? '' : 'Rol '.GiaMail::line($role)],
            ['Sobre la prueba', GiaMail::line($request->check_text)],
        ], fn (array $row) => $row[1] !== ''));
    }

    /** @return list<array{0: string, 1: string}> */
    private static function asked(AppRequest $request): array
    {
        return [
            ['Qué necesita', GiaMail::block($request->need)],
            ['Para qué', GiaMail::block($request->purpose)],
        ];
    }

    private static function panel(string $base, TrackedApp $app, AppRequest $request): string
    {
        return GiaMail::url($base, 'gestion-ia.panel.requests.show', ['app' => $app, 'ref' => $request->ref]);
    }

    private static function requesterReply(string $appName): string
    {
        return 'Recibes este aviso porque pediste esto en '.$appName.'.';
    }
}
