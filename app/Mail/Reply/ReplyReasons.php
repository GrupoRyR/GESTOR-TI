<?php

namespace App\Mail\Reply;

/**
 * Every reason code the reply poller writes next to an `ignored` or `error` outcome in the ledger, as a constant, and
 * its neutral Spanish label for the admin screen. Code that raises a reason must use these constants (a test fails on a
 * string literal), and a test fails when a constant has no label, so a new code cannot reach the screen unexplained.
 *
 * Two kinds of reason are built at run time and so have no constant: `graph_<HTTP status>` (a permanent Graph error on
 * one message; described by {@see self::label()}) and the class name of an unexpected exception (shown as the raw code).
 */
final class ReplyReasons
{
    // Ignored: the message was read and judged, and does not become a comment.
    public const NO_SENDER = 'no_sender';

    public const SELF = 'self';

    public const AUTO_REPLY = 'auto_reply';

    public const NO_TOKEN = 'no_token';

    public const APP_NOT_FOUND = 'app_not_found';

    public const SENDER_MISMATCH = 'sender_mismatch';

    public const BAD_TOKEN = 'bad_token';

    public const AUTH_FAILED = 'auth_failed';

    /** The receiving server kept answering temperror (it could not check the sender): the message was postponed and then dropped. */
    public const AUTH_TEMPERROR = 'auth_temperror';

    public const UNKNOWN_SENDER = SenderResolver::UNKNOWN;

    public const AMBIGUOUS_SENDER = SenderResolver::AMBIGUOUS;

    public const FORBIDDEN = 'forbidden';

    public const RATE_LIMITED = 'rate_limited';

    public const EMPTY_BODY = 'empty_body';

    public const GONE = 'gone';

    // Error: the message could not be read.
    public const GRAPH_UNFETCHABLE = 'graph_unfetchable';

    public const GRAPH_MALFORMED = 'graph_malformed';

    public const TOO_LARGE = 'too_large';

    /** @var array<string, string> code => label shown on /admin/respuestas */
    public const LABELS = [
        self::NO_SENDER => 'El mensaje no trae un remitente válido',
        self::SELF => 'Lo envió el propio buzón de servicio',
        self::AUTO_REPLY => 'Respuesta automática o aviso de rebote',
        self::NO_TOKEN => 'No trae la etiqueta de respuesta de la aplicación',
        self::APP_NOT_FOUND => 'La etiqueta apunta a una aplicación que no existe',
        self::SENDER_MISMATCH => 'Se envió en nombre de otra persona',
        self::BAD_TOKEN => 'La etiqueta no corresponde a este remitente',
        self::AUTH_FAILED => 'No se pudo comprobar quién envió el mensaje',
        self::AUTH_TEMPERROR => 'El servidor de correo no pudo verificar al remitente a tiempo (error temporal)',
        self::UNKNOWN_SENDER => 'El remitente no es un usuario conocido',
        self::AMBIGUOUS_SENDER => 'La dirección corresponde a más de un usuario',
        self::FORBIDDEN => 'El usuario no tiene permiso para comentar',
        self::RATE_LIMITED => 'Superó el límite de comentarios por hora',
        self::EMPTY_BODY => 'No hay texto propio (vacío o solo texto citado)',
        self::GONE => 'El mensaje ya no estaba en el buzón al leerlo',
        self::GRAPH_UNFETCHABLE => 'No se pudo leer el mensaje tras varios intentos',
        self::GRAPH_MALFORMED => 'Microsoft Graph respondió algo que no se pudo entender',
        self::TOO_LARGE => 'El mensaje es demasiado grande para leerlo (más de 1 MiB)',
    ];

    /** The Spanish label of a code, or null when it is not one of the known ones (the caller shows the raw code). */
    public static function label(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        if (isset(self::LABELS[$code])) {
            return self::LABELS[$code];
        }

        if (preg_match('/^graph_(\d{3})$/D', $code, $match) === 1) {
            return 'Microsoft Graph rechazó la lectura del mensaje (HTTP '.$match[1].')';
        }

        return null;
    }
}
