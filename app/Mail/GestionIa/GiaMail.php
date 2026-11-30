<?php

namespace App\Mail\GestionIa;

use App\Mail\Support\DeliverableBaseUrl;
use App\Mail\Support\PlainText;
use Carbon\CarbonInterface;

/**
 * What every Gestión IA e-mail shares: the base its links and logos are built from (APP_URL, never the request), the
 * Bogotá time, a clean subject and the X-Tracker headers. Pure helpers; nothing here touches the database.
 */
final class GiaMail
{
    public const TIMEZONE = 'America/Bogota';

    private const MAX_SUBJECT = 200;

    private const LOGO_PATH = '/images/brand/logo-segurex-blanco-email.png';

    private const HEADER_PATH = '/images/brand/email-header-segurex.jpg';

    /**
     * The base URL without a trailing slash.
     *
     * @throws \RuntimeException in production when APP_URL cannot work for the readers
     */
    public static function base(): string
    {
        return DeliverableBaseUrl::assert();
    }

    /**
     * The two images of emails.layout, both served from APP_URL.
     *
     * @return array{logoUrl: string, headerUrl: string}
     */
    public static function brand(string $base): array
    {
        return ['logoUrl' => $base.self::LOGO_PATH, 'headerUrl' => $base.self::HEADER_PATH];
    }

    /**
     * An absolute link to a named route on APP_URL, with an optional fragment (for example `correccion-12`).
     *
     * @param  array<int|string, mixed>|mixed  $parameters
     */
    public static function url(string $base, string $route, mixed $parameters = [], string $fragment = ''): string
    {
        return $base.route($route, $parameters, false).($fragment === '' ? '' : '#'.$fragment);
    }

    /** d/m/Y H:i in Bogotá time; empty when there is no time. */
    public static function time(?CarbonInterface $at): string
    {
        return $at === null ? '' : $at->copy()->setTimezone(self::TIMEZONE)->format('d/m/Y H:i');
    }

    /** One line without control characters, cut to 200 characters. */
    public static function subject(string $text): string
    {
        return rtrim(mb_substr(PlainText::line($text), 0, self::MAX_SUBJECT));
    }

    /** Text of a record for one line of the e-mail. */
    public static function line(?string $text): string
    {
        return PlainText::line((string) $text);
    }

    /**
     * Text of a record that may span lines (what changed, the technical report): valid UTF-8, line breaks kept as "\n",
     * every other control character removed. The view prints it escaped with `white-space: pre-line`.
     */
    public static function block(?string $text): string
    {
        $text = mb_convert_encoding((string) $text, 'UTF-8', 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);
        $text = (string) preg_replace('/[^\P{Cc}\n]|\p{Cf}/u', '', $text);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /**
     * The custom headers: the kind and the app code, printable ASCII only.
     *
     * @return array<string, string>
     */
    public static function headers(string $kind, string $appCode): array
    {
        return [
            'X-Tracker-Kind' => $kind,
            'X-Tracker-App' => substr((string) preg_replace('/[^\x20-\x7E]/', '', $appCode), 0, 100),
        ];
    }
}
