<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Reply\ReplyBody;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What of a reply becomes the comment: sanitized text, without the quoted original, the signature
 * and the mobile footers. Pure text in, text out.
 */
class ReplyBodyTest extends TestCase
{
    private const NEW_TEXT = "Gracias, lo reviso hoy.\nTe confirmo mañana.";

    /**
     * @return array<string, array{0: string}>
     */
    public static function quotedTails(): array
    {
        return [
            'Gmail es' => ["El jue, 5 nov 2026 a las 10:00, Ana Pérez <ana@segurex.test> escribió:\n> Nueva aplicación registrada\n> Más texto"],
            'Gmail es with parentheses' => ["El jue, 5 nov 2026 a las 10:00, Ana Pérez (<ana@segurex.test>) escribió:\n\n> algo"],
            'Apple es' => ["El 5 nov 2026, a las 10:00, Ana <ana@segurex.test> escribió:\n\nTexto original"],
            'Gmail pt' => ['Em qui., 5 de nov. de 2026 às 10:00, Ana Perez <ana@segurex.test> escreveu:
> citado'],
            'Gmail it' => ['Il giorno gio 5 nov 2026 alle ore 10:00 Ana Perez <ana@segurex.test> ha scritto:
> citato'],
            'Gmail en' => ["On Thu, Nov 5, 2026 at 10:00 AM Ana Perez <ana@segurex.test> wrote:\n> quoted"],
            'Gmail es wrapped onto the next line' => ["El jue, 5 nov 2026 a las 10:00, Ana Pérez\n<ana@segurex.test> escribió:\n> quoted"],
            'Gmail en wrapped onto the next line' => ["On Thu, Nov 5, 2026 at 10:00 AM Ana Perez\n<ana@segurex.test> wrote:\n> quoted"],
            'original message en' => ["-----Original Message-----\nFrom: Tracker\nSent: Thursday\nSubject: x\n\nbody"],
            'mensaje original' => ["----- Mensaje original -----\nDe: Tracker\nTexto"],
            'mensaje reenviado' => ["---------- Mensaje reenviado ----------\nDe: Tracker\nTexto"],
            'forwarded message' => ["---------- Forwarded message ---------\nFrom: Tracker\nText"],
            'Outlook es header block' => ["De: Tracker <tracker@example.test>\nEnviado el: jueves, 5 de noviembre de 2026 10:00\nPara: Ana\nAsunto: Nueva aplicación\n\nTexto original"],
            'Outlook en header block' => ["From: Tracker <tracker@example.test>\nSent: Thursday, November 5, 2026 10:00 AM\nTo: Ana\nSubject: Nueva aplicación\n\nOriginal text"],
            'Outlook block after a line of underscores' => ["________________________________\nDe: Tracker <tracker@example.test>\nEnviado: jueves\nPara: Ana\nAsunto: x\n\nTexto"],
            'Outlook block with Cc' => ["From: Tracker\nTo: Ana\nCc: Jhon\nSubject: x\n\nText"],
            'signature delimiter with a trailing space' => ["-- \nAna Pérez\nGerente"],
            'signature delimiter alone' => ["--\nAna Pérez\nGerente"],
            'our own footer' => ["Recibes este correo porque estás en la lista de notificaciones de la app Implementación de Apps.\nPuedes responder a este correo: tu respuesta se publicará como comentario en la aplicación."],
        ];
    }

    #[DataProvider('quotedTails')]
    public function test_the_part_above_the_first_marker_is_kept(string $tail): void
    {
        $this->assertSame(self::NEW_TEXT, ReplyBody::clean(self::NEW_TEXT."\n\n".$tail));
    }

    #[DataProvider('quotedTails')]
    public function test_a_reply_that_is_only_the_marker_and_the_quote_is_empty(string $tail): void
    {
        $this->assertSame('', ReplyBody::clean($tail));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function mobileFooters(): array
    {
        return [
            'iPhone es' => ['Enviado desde mi iPhone'],
            'iPhone en' => ['Sent from my iPhone'],
            'Outlook en' => ['Get Outlook for iOS <https://aka.ms/o0ukef>'],
            'Outlook es' => ['Obtener Outlook para Android <https://aka.ms/ghei36>'],
        ];
    }

    #[DataProvider('mobileFooters')]
    public function test_a_short_mobile_footer_among_the_last_lines_is_cut(string $footer): void
    {
        $this->assertSame(self::NEW_TEXT, ReplyBody::clean(self::NEW_TEXT.'

'.$footer));
        $this->assertSame(self::NEW_TEXT, ReplyBody::clean(self::NEW_TEXT.'

'.$footer.'

Saludos
Ana'));
        $this->assertSame('', ReplyBody::clean($footer));
    }

    #[DataProvider('mobileFooters')]
    public function test_a_mobile_footer_followed_by_the_quote_is_cut_too(string $footer): void
    {
        $text = self::NEW_TEXT.'

'.$footer.'

El jue, 5 nov 2026 a las 10:00, Ana <ana@segurex.test> escribió:
'.str_repeat('> x
', 30);

        $this->assertSame(self::NEW_TEXT, ReplyBody::clean($text));
    }

    public function test_a_paragraph_that_merely_starts_with_those_words_is_kept(): void
    {
        $text = 'Enviado desde mi correo corporativo ayer el archivo con las correcciones que pidieron en la reunión del lunes, favor confirmar recibo.
Sent from my understanding of the spec, the field is optional.
Obtener Outlook para todos los equipos es otra tarea que dejo pendiente.
l1
l2
l3
l4
l5
l6
l7';

        $this->assertSame($text, ReplyBody::clean($text));
    }

    public function test_a_short_footer_line_far_above_the_end_is_kept(): void
    {
        $text = 'Sent from my notes: ok
uno
dos
tres
cuatro
cinco
seis
siete';

        $this->assertSame($text, ReplyBody::clean($text));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sentencesThatAreNotMarkers(): array
    {
        return [
            'escribió with a date but no colon' => ['El 5 de noviembre de 2026 Juan escribió el informe.'],
            'wrote with a date but no colon' => ['On 5 Nov 2026 he wrote the summary.'],
            'colon is not the end' => ['El 5 de noviembre Ana escribió: pendiente de revisar'],
            'mid-sentence' => ['Como ya dijo Ana, que el 5 escribió: eso'],
            'escreveu mid-sentence' => ['Em 2026 ele escreveu muito'],
            'ha scritto mid-sentence' => ['Il 5 nov ha scritto a tutti.'],
        ];
    }

    #[DataProvider('sentencesThatAreNotMarkers')]
    public function test_sentences_that_only_resemble_the_marker_are_kept(string $sentence): void
    {
        $text = 'Hola.
'.$sentence.'
Gracias.';

        $this->assertSame($text, ReplyBody::clean($text));
    }

    public function test_a_reply_written_below_the_quote_is_ignored_as_empty(): void
    {
        $text = 'El jue, 5 nov 2026 a las 10:00, Tracker <tracker@example.test> escribió:
> Nueva aplicación registrada

Mi respuesta debajo de la cita.';

        $this->assertSame('', ReplyBody::clean($text));
    }

    public function test_quoted_lines_are_dropped_and_the_text_between_them_is_kept(): void
    {
        $text = "> Pregunta original\nMi respuesta en línea.\n> otra línea\n>> citado dos veces\nFin.";

        $this->assertSame("Mi respuesta en línea.\nFin.", ReplyBody::clean($text));
    }

    public function test_a_reply_with_only_quoted_text_is_empty(): void
    {
        $this->assertSame('', ReplyBody::clean("> uno\n> dos\n>\n> tres"));
    }

    public function test_the_word_wrote_or_escribio_inside_a_normal_sentence_does_not_cut(): void
    {
        $text = "Ana escribió el informe ayer y Juan wrote the summary.\nEl lunes Pedro escribió: que no llega.\nOn Monday we meet.\nGracias.";

        $this->assertSame($text, ReplyBody::clean($text));
    }

    public function test_a_line_starting_with_de_or_from_is_not_a_header_block_by_itself(): void
    {
        $text = "De: mi parte, gracias por el aviso.\nFrom: now on I will check it.\nSaludos";

        $this->assertSame($text, ReplyBody::clean($text));
    }

    public function test_a_double_dash_inside_a_line_is_not_a_signature(): void
    {
        $text = "El valor -- según el equipo -- es 5.\nOk";

        $this->assertSame($text, ReplyBody::clean($text));
    }

    public function test_html_like_text_stays_as_plain_text(): void
    {
        $text = '<script>alert(1)</script> <b>negrita</b> & "comillas"';

        $this->assertSame($text, ReplyBody::clean($text));
    }

    // --- sanitizing -----------------------------------------------------------------

    public function test_nul_and_control_characters_are_removed_but_tab_and_line_feed_stay(): void
    {
        $this->assertSame("a\tb[31m\nc", ReplyBody::clean("a\x00\x01\t\x08b\x1B[31m\x7F\nc\u{0085}\u{009F}\x1B"));
    }

    public function test_bidi_controls_and_invisible_format_characters_are_removed(): void
    {
        $dirty = "Pago\u{202E}gpj.exe\u{202C} \u{200B}ok\u{200E}\u{FEFF}\u{2066}x\u{2069}\u{00AD}";

        $this->assertSame('Pagogpj.exe okx', ReplyBody::clean($dirty));
    }

    public function test_invalid_utf8_is_repaired_into_valid_utf8(): void
    {
        $clean = ReplyBody::clean("Hola \xC3\x28 mundo \xFF fin");

        $this->assertTrue(mb_check_encoding($clean, 'UTF-8'));
        $this->assertStringStartsWith('Hola ', $clean);
        $this->assertStringEndsWith(' fin', $clean);
    }

    public function test_crlf_and_lone_cr_become_line_feeds(): void
    {
        $this->assertSame("a\nb\nc", ReplyBody::clean("a\r\nb\rc"));
    }

    public function test_line_and_paragraph_separators_become_line_feeds(): void
    {
        $this->assertSame("a\nb\nc", ReplyBody::clean("a\u{2028}b\u{2029}c"));
    }

    public function test_three_or_more_blank_lines_collapse_to_two_and_the_text_is_trimmed(): void
    {
        $this->assertSame("a\n\nb\n\nc", ReplyBody::clean("\n\n  a\n\n\n\n\n   \n\nb\n\n\nc  \n\n"));
    }

    public function test_trailing_spaces_are_removed_from_each_line(): void
    {
        $this->assertSame("a\nb", ReplyBody::clean("a   \nb\t "));
    }

    // --- the cap --------------------------------------------------------------------

    public function test_a_long_reply_is_cut_at_5000_characters_with_a_marker(): void
    {
        $clean = ReplyBody::clean(str_repeat('x', 6000));

        $this->assertSame(str_repeat('x', 5000)."\n[mensaje recortado]", $clean);
    }

    public function test_the_cut_is_on_a_character_boundary(): void
    {
        $clean = ReplyBody::clean(str_repeat('ñ', 5001));

        $this->assertTrue(mb_check_encoding($clean, 'UTF-8'));
        $this->assertSame(str_repeat('ñ', 5000)."\n[mensaje recortado]", $clean);
    }

    public function test_a_reply_of_exactly_5000_characters_is_not_marked(): void
    {
        $this->assertSame(str_repeat('é', 5000), ReplyBody::clean(str_repeat('é', 5000)));
    }

    public function test_the_text_cut_off_never_ends_with_spaces_before_the_marker(): void
    {
        $clean = ReplyBody::clean(str_repeat('x', 4999).' '.str_repeat('y', 100));

        $this->assertSame(str_repeat('x', 4999)."\n[mensaje recortado]", $clean);
    }

    public function test_the_quoted_part_never_counts_against_the_cap(): void
    {
        $this->assertSame('Ok', ReplyBody::clean("Ok\n\nOn Thu, Nov 5, 2026 at 10:00 AM Ana <a@b.test> wrote:\n".str_repeat("> x\n", 5000)));
    }
}
