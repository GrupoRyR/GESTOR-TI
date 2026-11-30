<?php

namespace App\Mail\Support;

/**
 * Text made safe to put on one line of an e-mail (subject, list line): valid UTF-8, with control
 * characters, line breaks and line/paragraph separators collapsed to a single space.
 */
final class PlainText
{
    public static function line(string $text): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');

        return trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\s]+/u', ' ', $text));
    }

    /**
     * At most $length characters, cut on a character boundary, with an ellipsis when something was cut.
     */
    public static function excerpt(string $text, int $length): string
    {
        $text = self::line($text);

        return mb_strlen($text) <= $length ? $text : rtrim(mb_substr($text, 0, $length)).'…';
    }
}
