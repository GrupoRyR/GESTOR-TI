<?php

namespace App\Mail\Support;

/**
 * How a person appears in an e-mail: their display name, "Sistema" when there is none, and a generic
 * text when the "name" is an e-mail address (the sign-in falls back to the address when the token has
 * no name claim). An address must never reach an e-mail body.
 */
final class ActorLabel
{
    public static function for(?string $name): string
    {
        $name = PlainText::line((string) $name);

        if ($name === '') {
            return 'Sistema';
        }

        return str_contains($name, '@') ? 'Una persona del equipo' : $name;
    }
}
