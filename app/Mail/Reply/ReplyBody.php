<?php

namespace App\Mail\Reply;

/**
 * Turns the plain-text body of a reply into the text of a comment: sanitized, without the quoted
 * original, the signature and the mobile footers, and cut to a safe length. Pure text in, text out.
 *
 * Only what the person wrote ABOVE the first quote marker is kept (top-posting is how replies to
 * these e-mails are written). Lines that start with ">" are dropped one by one, so an answer written
 * between quoted lines survives. The output is plain text: it is stored as it is and every view
 * prints it escaped.
 */
final class ReplyBody
{
    /** The same limit as a comment written on the web. */
    public const MAX_LENGTH = 5000;

    public const CUT_MARKER = "\n[mensaje recortado]";

    private const DELIMITER = '/^-{2,}\s*(?:original message|mensaje original|mensaje reenviado|forwarded message|message d\'origine)\s*-{2,}$/iu';

    private const FORWARD_START = '/^(?:begin forwarded message|inicio del mensaje reenviado)\s*:?$/iu';

    private const MOBILE_FOOTER = '/^(?:enviado desde mi |sent from my |obtener outlook para |get outlook for |enviado desde outlook|sent from outlook|enviado desde yahoo|sent from yahoo)/iu';

    /** Our own footer, when a client quotes it without the ">" marks. */
    private const OWN_FOOTER = '/^(?:recibes este correo porque|puedes responder a este correo)/iu';

    /** A mobile footer is a short line among the last non-empty lines of the reply. */
    private const FOOTER_WINDOW = 6;

    private const FOOTER_MAX_LENGTH = 100;

    private const HEADER_FIRST = '/^(?:de|from|von)\s*:\s*\S/iu';

    private const HEADER_FIELD = '/^(?:enviado(?: el)?|sent|para|to|asunto|subject|cc|fecha|date)\s*:/iu';

    private const WROTE = '/^(?:el|on|le|am|em|il)\s.+\s(?:escribió|escribio|ha escrito|wrote|a écrit|schrieb|escreveu|ha scritto)\s*:$/iu';

    /**
     * The comment text for a reply body; an empty string when nothing is left.
     */
    public static function clean(string $body): string
    {
        $text = self::tidy(self::sanitize($body));
        $text = self::tidy(self::withoutQuotedParts($text));

        if (mb_strlen($text) > self::MAX_LENGTH) {
            $text = rtrim(mb_substr($text, 0, self::MAX_LENGTH)).self::CUT_MARKER;
        }

        return $text;
    }

    /**
     * Valid UTF-8, LF line breaks, no NUL, no control, bidi or invisible format characters.
     */
    private static function sanitize(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);
        $text = str_replace("\u{00A0}", ' ', $text);

        // C0 and C1 controls except tab and line feed, then every "format" character (bidi overrides and
        // isolates, zero-width spaces and joiners, BOM, soft hyphen...).
        $text = preg_replace('/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}-\x{009F}]|\p{Cf}/u', '', $text);

        return $text ?? '';
    }

    /**
     * No trailing spaces, at most two line breaks in a row, no blank edges.
     */
    private static function tidy(string $text): string
    {
        $text = preg_replace('/[ \t]+$/m', '', $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    private static function withoutQuotedParts(string $text): string
    {
        $lines = explode("\n", $text);
        $kept = [];

        foreach ($lines as $i => $line) {
            if (self::startsQuotedPart($lines, $i)) {
                break;
            }

            if (! str_starts_with(ltrim($line), '>')) {
                $kept[] = $line;
            }
        }

        return implode("\n", self::withoutMobileFooter($kept));
    }

    /**
     * Cuts a mobile footer ("Enviado desde mi iPhone", "Get Outlook for iOS"), which is a short standalone line
     * near the end of what is left. The same words starting a longer line, or a line far from the end, are text.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function withoutMobileFooter(array $lines): array
    {
        $filled = array_keys(array_filter($lines, fn (string $line) => trim($line) !== ''));

        foreach (array_slice($filled, -self::FOOTER_WINDOW) as $i) {
            $line = trim($lines[$i]);

            if (mb_strlen($line) <= self::FOOTER_MAX_LENGTH && preg_match(self::MOBILE_FOOTER, $line) === 1) {
                return array_slice($lines, 0, $i);
            }
        }

        return $lines;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function startsQuotedPart(array $lines, int $i): bool
    {
        $line = trim($lines[$i]);

        if ($line === '') {
            return false;
        }

        if ($line === '--'
            || preg_match(self::DELIMITER, $line) === 1
            || preg_match(self::FORWARD_START, $line) === 1
            || preg_match(self::OWN_FOOTER, $line) === 1) {
            return true;
        }

        // A lone line of underscores, as Outlook draws it above the header block.
        if (preg_match('/^_{5,}$/', $line) === 1) {
            return self::isHeaderBlock($lines, self::nextNonBlank($lines, $i));
        }

        return self::isHeaderBlock($lines, $i) || self::isWroteLine($lines, $i);
    }

    /**
     * "De: x" followed within three lines by at least two more header fields (Enviado, Para, Asunto, Cc...).
     *
     * @param  list<string>  $lines
     */
    private static function isHeaderBlock(array $lines, ?int $i): bool
    {
        if ($i === null || preg_match(self::HEADER_FIRST, trim($lines[$i])) !== 1) {
            return false;
        }

        $fields = 0;
        for ($k = $i + 1; $k <= $i + 3 && $k < count($lines); $k++) {
            if (preg_match(self::HEADER_FIELD, trim($lines[$k])) === 1) {
                $fields++;
            }
        }

        return $fields >= 2;
    }

    /**
     * "El <date> <name> <email> escribió:" / "On ... wrote:", which clients wrap onto the next lines.
     * It must start the line, end with the verb and a colon and carry a date or an address, so a sentence
     * that only contains the word does not count.
     *
     * @param  list<string>  $lines
     */
    private static function isWroteLine(array $lines, int $i): bool
    {
        $joined = '';

        for ($k = $i; $k <= $i + 2 && $k < count($lines); $k++) {
            $joined = trim($joined.' '.trim($lines[$k]));

            if (preg_match(self::WROTE, $joined) === 1 && preg_match('/[\d@]/', $joined) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function nextNonBlank(array $lines, int $i): ?int
    {
        for ($k = $i + 1; $k < count($lines); $k++) {
            if (trim($lines[$k]) !== '') {
                return $k;
            }
        }

        return null;
    }
}
