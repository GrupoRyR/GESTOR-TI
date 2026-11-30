<?php

namespace App\Mail\NewApp;

use App\Mail\Reply\ReplyToken;
use App\Mail\Reply\ReplyTokenConfigurationException;
use App\Mail\Support\ActorLabel;
use App\Mail\Support\PlainText;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The "new app" e-mail: subject, HTML body and custom headers for one app.
 *
 * Pure rendering: it reads the model, touches no database and sends nothing, so the
 * producer (NewAppNotifier) and the preview command share it. Every value goes to the
 * Blade view as plain text and the view prints it with {{ }}.
 *
 * It reads the model's raw attributes through the tolerant readers of TrackedApp, never the
 * enum casts, so a legacy value outside an enum renders as text instead of throwing. It also
 * works inside the model's "created" event, where the original attributes are not synced yet.
 */
final class NewAppEmail
{
    private const MAX_SUBJECT = 200;

    private const EXCERPT_LENGTH = 300;

    /** 2x (440x71) copy of the brand logo, shown at 220x35: the full-size original is 49 KB, this one about 6 KB. */
    private const LOGO_PATH = '/images/brand/logo-segurex-blanco-email.png';

    /** Header background: the stand photo and the kit's veil baked into one 1200x240 JPEG (about 29 KB), shown at 600x120. */
    private const HEADER_PATH = '/images/brand/email-header-segurex.jpg';

    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly string $subject,
        public readonly string $html,
        public readonly array $headers,
        private readonly int $appId,
        private readonly string $code,
    ) {}

    /**
     * @param  string|null  $creator  display name of who created the app; null means the system (never an e-mail address)
     */
    public static function build(TrackedApp $app, ?string $creator): self
    {
        $attributes = $app->getAttributes();
        $text = fn (string $column): string => self::clean((string) ($attributes[$column] ?? ''));
        $code = $text('code');
        $name = $text('name');

        // The base comes from configuration, never from the request: a forged Host header
        // must not decide where the links of an e-mail point.
        $base = rtrim((string) config('app.url'), '/');

        $html = view('emails.new-app', [
            'logoUrl' => $base.self::LOGO_PATH,
            'headerUrl' => $base.self::HEADER_PATH,
            'url' => $base.route('apps.show', [$app], false),
            'code' => $code,
            'name' => $name,
            // The line "you can reply to this e-mail" is promised only while the inbox is being read.
            // The body is frozen in the outbox row, so an e-mail queued before replies were enabled never has it.
            'canReply' => config('graph.inbound.enabled') === true,
            'creator' => ActorLabel::for($creator),
            'status' => $app->statusLabel(),
            'progress' => max(0, min(100, (int) ($attributes['progress'] ?? 0))),
            'rows' => self::rows($app, $attributes),
            'excerpt' => self::excerpt((string) ($attributes['description'] ?? '')),
        ])->render();

        return new self(
            self::subject($code, $name),
            $html,
            [
                'X-Tracker-Kind' => OutboundEmail::KIND_NEW_APP,
                // Header values must be printable ASCII.
                'X-Tracker-App' => substr((string) preg_replace('/[^\x20-\x7E]/', '', $code), 0, 100),
            ],
            (int) $app->getKey(),
            $code,
        );
    }

    /**
     * The subject for one recipient: the common subject plus that address's reply tag, appended after
     * the 200-character cap so it is never cut. A reply to the e-mail is matched back to the app by the
     * tag. An app whose code has a shape the tag cannot carry (legacy data) gets the common subject.
     *
     * @throws ReplyTokenConfigurationException when APP_KEY is not usable
     */
    public function subjectFor(string $recipient): string
    {
        if (! ReplyToken::canTag($this->code)) {
            return $this->subject;
        }

        return $this->subject.' '.ReplyToken::tagFor($this->code, $this->appId, $recipient);
    }

    /**
     * One line: control characters, line breaks and line separators become a space, then it is cut to 200 characters.
     */
    private static function subject(string $code, string $name): string
    {
        $subject = self::clean('Nueva aplicación '.$code.' · '.$name);

        return rtrim(mb_substr($subject, 0, self::MAX_SUBJECT));
    }

    /**
     * The label / value rows of the summary; an empty value leaves its row out.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<array{0: string, 1: string}>
     */
    private static function rows(TrackedApp $app, array $attributes): array
    {
        // No priority row on purpose: the web form applies rank and tier right after the app is
        // saved, so at this moment most apps have none. The e-mail states what existed at creation.
        $rows = [
            ['Empresa', self::clean((string) $app->companyLabel())],
            ['Origen', self::clean($app->originLabel())],
            ['Responsable', self::clean((string) ($attributes['owner_name'] ?? ''))],
            ['Fecha objetivo', self::date($attributes['target_date'] ?? null)],
        ];

        return array_values(array_filter($rows, fn (array $row) => $row[1] !== ''));
    }

    /**
     * d/m/Y, or the stored text when it is not a date (legacy data).
     */
    private static function date(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            return Carbon::parse($value)->format('d/m/Y');
        } catch (Throwable) {
            return self::clean((string) $value);
        }
    }

    /**
     * About 300 characters, cut on a character boundary (never in the middle of a multibyte one), with an ellipsis.
     */
    private static function excerpt(string $description): string
    {
        $text = self::clean($description);

        if (mb_strlen($text) <= self::EXCERPT_LENGTH) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, self::EXCERPT_LENGTH)).'…';
    }

    private static function clean(string $text): string
    {
        return PlainText::line($text);
    }
}
