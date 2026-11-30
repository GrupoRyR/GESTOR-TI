<?php

namespace App\Mail\Digest;

use App\Mail\Support\ActorLabel;
use App\Mail\Support\DeliverableBaseUrl;
use App\Mail\Support\PlainText;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use App\Support\Audit\AuditTimeline;
use Carbon\CarbonInterface;

/**
 * The daily digest: subject, HTML and headers for one DigestWindow.
 *
 * Pure rendering: it reads the entries it is given (plus the apps table for names and links),
 * writes nothing and sends nothing, so digest:send and its --dry-run share it. The wording of a
 * change comes from AuditTimeline, the same Spanish text as the history on the app page. Every value
 * goes to the view as plain text, printed with {{ }}.
 *
 * The header counts always describe the whole window. The lists are capped (the LAST PER_APP_LIMIT changes
 * per app, TOTAL_LIMIT in all, NEW_APPS_LIMIT new apps) and say honestly how many were left out.
 *
 * Priority reorders: moving one app shifts the ranks of others, and SetAppPriority marks each of those
 * side-effect entries with `shift`. They are folded into one "Reordenó prioridades" line per person and
 * minute, never get a block of their own, and are not counted: the moved app's own entry is the one
 * priority change (and the one app with changes) of that reorder. The subject's "cambios" are the
 * entries that are not shifts.
 */
final class DigestEmail
{
    public const PER_APP_LIMIT = 15;

    public const TOTAL_LIMIT = 150;

    public const NEW_APPS_LIMIT = 50;

    public const REORDER_APPS_LIMIT = 20;

    public const REORDER_LINES_LIMIT = 20;

    private const COMMENT_EXCERPT = 200;

    private const LOGO_PATH = '/images/brand/logo-segurex-blanco-email.png';

    /** Header background: the stand photo and the kit's veil baked into one 1200x240 JPEG, shown at 600x120. */
    private const HEADER_PATH = '/images/brand/email-header-segurex.jpg';

    /** Spanish abbreviations, fixed here so the subject never depends on the server's locale data. */
    private const MONTHS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    /**
     * @param  array<string, string>  $headers
     * @param  array{entries: int, new_apps: int, apps_changed: int, comments: int, priority_changes: int}  $counts
     */
    private function __construct(
        public readonly string $subject,
        public readonly string $html,
        public readonly array $headers,
        public readonly array $counts,
    ) {}

    /**
     * @throws \RuntimeException in production when APP_URL cannot produce working links
     */
    public static function build(DigestWindow $window, CarbonInterface $now): self
    {
        $base = DeliverableBaseUrl::assert();
        $entries = $window->entries->all();
        $owners = AuditTimeline::ownerNames($entries);
        $appType = (new TrackedApp)->getMorphClass();
        $commentType = (new Comment)->getMorphClass();

        $counts = ['entries' => 0, 'new_apps' => 0, 'apps_changed' => 0, 'comments' => 0, 'priority_changes' => 0];
        $created = [];
        $changes = [];
        $shifts = [];

        foreach ($entries as $entry) {
            $isApp = $entry->auditable_type === $appType;
            $isComment = $entry->auditable_type === $commentType;
            $old = is_array($entry->old_values) ? $entry->old_values : [];
            $new = is_array($entry->new_values) ? $entry->new_values : [];

            if ($isApp && $entry->event === 'updated' && ($new['shift'] ?? false) === true) {
                $shifts[] = $entry;

                continue;
            }

            if ($isApp && $entry->event === 'created') {
                $counts['new_apps']++;
                $created[] = $entry;

                continue;
            }

            if ($isComment) {
                $counts['comments']++;
            }

            if ($isApp && $entry->event === 'updated' && array_intersect(['priority_rank', 'priority_tier'], array_keys($old + $new)) !== []) {
                $counts['priority_changes']++;
            }

            $changes[(int) $entry->app_id][] = [
                'entry' => $entry,
                'line' => self::line($entry, $isComment, AuditTimeline::describe($entry, $owners)),
            ];
        }

        $counts['entries'] = count($entries) - count($shifts);
        $counts['apps_changed'] = count(array_diff_key($changes, [0 => true]));

        $apps = self::apps(array_merge(
            array_keys($changes),
            array_map(fn (AuditEntry $e) => (int) $e->app_id, $created),
            array_map(fn (AuditEntry $e) => (int) $e->app_id, $shifts),
        ));
        $blocks = self::blocks($changes, $apps, $base);
        [$blocks, $omittedChanges, $omittedApps] = self::cap($blocks);

        $date = $now->copy()->timezone(DigestSchedule::TIMEZONE);
        $dateLabel = $date->day.' '.self::MONTHS[$date->month - 1].' '.$date->year;
        $subject = 'Resumen diario · '.$dateLabel.' · '.self::count($counts['entries'], 'cambio', 'cambios');

        $newApps = array_map(fn (AuditEntry $entry) => self::newApp($entry, $apps, $base), array_slice($created, 0, self::NEW_APPS_LIMIT));

        $html = view('emails.digest', [
            'logoUrl' => $base.self::LOGO_PATH,
            'headerUrl' => $base.self::HEADER_PATH,
            'homeUrl' => $base.route('home', [], false),
            'dateLabel' => $dateLabel,
            'preheader' => self::count($counts['entries'], 'cambio', 'cambios').' desde el último resumen: '
                .self::count($counts['new_apps'], 'aplicación nueva', 'aplicaciones nuevas').', '
                .self::count($counts['apps_changed'], 'aplicación con cambios', 'aplicaciones con cambios').', '
                .self::count($counts['comments'], 'comentario', 'comentarios').'.',
            'counts' => $counts,
            'newApps' => $newApps,
            'newAppsMore' => max(0, count($created) - self::NEW_APPS_LIMIT),
            'blocks' => $blocks,
            'reorders' => self::reorders($shifts, $apps),
            'notice' => self::notice($window),
            'omittedLine' => $omittedChanges === 0 ? null : 'y '.self::count($omittedChanges, 'cambio', 'cambios').' más en '
                .self::count($omittedApps, 'aplicación', 'aplicaciones').'; consulta cada aplicación.',
        ])->render();

        return new self($subject, $html, ['X-Tracker-Kind' => OutboundEmail::KIND_DAILY_DIGEST], $counts);
    }

    /**
     * One list line: "05/11 14:07 · Ana Pérez · Estado: En desarrollo → En pruebas" or
     * "05/11 15:30 · Luis Gómez comentó: «…»".
     *
     * @param  array{at: mixed, title: string, changes: list<array{label: string, old: ?string, new: string}>}  $described
     */
    private static function line(AuditEntry $entry, bool $isComment, array $described): string
    {
        $time = $described['at']?->format('d/m H:i') ?? '—';
        $actor = ActorLabel::for($entry->user?->name);

        if ($isComment) {
            // A comment with no person behind it (a reply by e-mail from a removed user): not "the system".
            $actor = $entry->user === null ? 'Alguien' : $actor;
            $body = is_array($entry->new_values) ? ($entry->new_values['body'] ?? '') : '';
            $excerpt = PlainText::excerpt(is_scalar($body) ? (string) $body : '', self::COMMENT_EXCERPT);

            return $time.' · '.$actor.' comentó'.($excerpt === '' ? '.' : ': «'.$excerpt.'»');
        }

        if ($entry->event === 'updated' && $described['changes'] !== []) {
            $text = implode('; ', array_map(
                fn (array $change) => $change['label'].': '.($change['old'] ?? 'vacío').' → '.$change['new'],
                $described['changes'],
            ));
        } else {
            $text = $described['title'];
        }

        return $time.' · '.$actor.' · '.PlainText::line($text);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, object{id: int, code: string, name: string}>
     */
    private static function apps(array $ids): array
    {
        $ids = array_values(array_filter(array_unique($ids)));

        return $ids === [] ? [] : TrackedApp::query()->toBase()->whereIn('id', $ids)->get(['id', 'code', 'name'])->keyBy('id')->all();
    }

    /**
     * One block per app, ordered by code; a deleted app is named from its audit values and has no link.
     *
     * @param  array<int, list<array{entry: AuditEntry, line: string}>>  $changes
     * @param  array<int, object{id: int, code: string, name: string}>  $apps
     * @return list<array{title: string, url: ?string, deleted: bool, lines: list<string>, more: int, sort: string}>
     */
    private static function blocks(array $changes, array $apps, string $base): array
    {
        $blocks = [];

        foreach ($changes as $appId => $items) {
            $app = $apps[$appId] ?? null;
            $lines = array_column($items, 'line');

            if ($app !== null) {
                $code = PlainText::line((string) $app->code);
                $blocks[] = [
                    'title' => $code.' · '.PlainText::line((string) $app->name),
                    'url' => $base.route('apps.show', ['app' => (string) $app->code], false),
                    'deleted' => false,
                    'lines' => $lines,
                    'more' => 0,
                    'sort' => $code,
                ];

                continue;
            }

            if ($appId === 0) {
                $blocks[] = ['title' => 'Cambios sin aplicación', 'url' => null, 'deleted' => true, 'lines' => $lines, 'more' => 0, 'sort' => '~'];

                continue;
            }

            [$code, $name] = self::knownIdentity(array_column($items, 'entry'));
            $blocks[] = [
                'title' => 'Aplicación eliminada'.($code !== '' ? ' · '.$code : '').($name !== '' ? ' · '.$name : ''),
                'url' => null,
                'deleted' => true,
                'lines' => $lines,
                'more' => 0,
                'sort' => $code === '' ? '~' : $code,
            ];
        }

        usort($blocks, fn (array $a, array $b) => strnatcasecmp($a['sort'], $b['sort']));

        return $blocks;
    }

    /**
     * The last code and name the audit values show for an app that no longer exists.
     *
     * @param  list<AuditEntry>  $entries
     * @return array{0: string, 1: string}
     */
    private static function knownIdentity(array $entries): array
    {
        $code = '';
        $name = '';

        foreach (array_reverse($entries) as $entry) {
            foreach ([$entry->old_values, $entry->new_values] as $values) {
                if (! is_array($values)) {
                    continue;
                }
                if ($code === '' && isset($values['code']) && is_scalar($values['code'])) {
                    $code = PlainText::line((string) $values['code']);
                }
                if ($name === '' && isset($values['name']) && is_scalar($values['name'])) {
                    $name = PlainText::line((string) $values['name']);
                }
            }
        }

        return [$code, $name];
    }

    /**
     * Applies the caps: PER_APP_LIMIT per block, TOTAL_LIMIT in all. Apps that no longer fit are
     * left out whole and reported in one line.
     *
     * @param  list<array{title: string, url: ?string, deleted: bool, lines: list<string>, more: int, sort: string}>  $blocks
     * @return array{0: list<array{title: string, url: ?string, deleted: bool, lines: list<string>, more: int, sort: string}>, 1: int, 2: int}
     */
    private static function cap(array $blocks): array
    {
        $remaining = self::TOTAL_LIMIT;
        $kept = [];
        $omittedChanges = 0;
        $omittedApps = 0;

        foreach ($blocks as $block) {
            $total = count($block['lines']);
            $visible = min(self::PER_APP_LIMIT, $remaining, $total);

            if ($visible === 0) {
                $omittedChanges += $total;
                $omittedApps++;

                continue;
            }

            $remaining -= $visible;
            // The newest changes stay (in chronological order); the earlier ones are counted.
            $block['lines'] = array_slice($block['lines'], -$visible);
            $block['more'] = $total - $visible;
            $block['moreLine'] = $block['more'] === 0 ? null : 'y '.$block['more'].($block['more'] === 1 ? ' cambio anterior' : ' cambios anteriores')
                .($block['url'] === null ? '.' : '; consulta la aplicación.');
            $kept[] = $block;
        }

        return [$kept, $omittedChanges, $omittedApps];
    }

    /**
     * @param  array<int, object{id: int, code: string, name: string}>  $apps
     * @return array{code: string, name: string, creator: string, url: ?string}
     */
    private static function newApp(AuditEntry $entry, array $apps, string $base): array
    {
        $values = is_array($entry->new_values) ? $entry->new_values : [];
        $app = $apps[(int) $entry->app_id] ?? null;
        $text = fn (string $key): string => PlainText::line(is_scalar($values[$key] ?? null) ? (string) $values[$key] : '');

        return [
            'code' => $text('code') !== '' ? $text('code') : PlainText::line((string) ($app->code ?? '')),
            'name' => $text('name') !== '' ? $text('name') : PlainText::line((string) ($app->name ?? '')),
            'creator' => ActorLabel::for($entry->user?->name),
            'url' => $app === null ? null : $base.route('apps.show', ['app' => (string) $app->code], false),
        ];
    }

    /**
     * One line per person and minute: "05/11 10:15 · Ana Pérez · Reordenó prioridades: APP-02 #1→#2, APP-03 #2→#3".
     *
     * @param  list<AuditEntry>  $shifts  ascending by id
     * @param  array<int, object{id: int, code: string, name: string}>  $apps
     * @return list<string>
     */
    private static function reorders(array $shifts, array $apps): array
    {
        $groups = [];
        foreach ($shifts as $entry) {
            $groups[($entry->user_id ?? 0).'|'.$entry->created_at?->format('Y-m-d H:i')][] = $entry;
        }

        $lines = [];
        foreach ($groups as $group) {
            $first = $group[0];
            $moves = array_map(function (AuditEntry $entry) use ($apps): string {
                $code = isset($apps[(int) $entry->app_id]) ? PlainText::line((string) $apps[(int) $entry->app_id]->code) : '(app eliminada)';
                $rank = fn (mixed $values): string => is_array($values) && isset($values['priority_rank']) && is_numeric($values['priority_rank']) ? '#'.(int) $values['priority_rank'] : '#?';

                return $code.' '.$rank($entry->old_values).'→'.$rank($entry->new_values);
            }, $group);

            $shown = implode(', ', array_slice($moves, 0, self::REORDER_APPS_LIMIT));
            $hidden = count($moves) - self::REORDER_APPS_LIMIT;

            $lines[] = ($first->created_at?->format('d/m H:i') ?? '—').' · '.ActorLabel::for($first->user?->name)
                .' · Reordenó prioridades: '.$shown.($hidden > 0 ? ', y '.$hidden.' más' : '');
        }

        $extra = count($lines) - self::REORDER_LINES_LIMIT;
        $lines = array_slice($lines, 0, self::REORDER_LINES_LIMIT);
        if ($extra > 0) {
            $lines[] = 'y '.self::count($extra, 'reordenamiento', 'reordenamientos').' más.';
        }

        return $lines;
    }

    /**
     * Said only when the cap left entries for the next digest.
     */
    private static function notice(DigestWindow $window): ?string
    {
        if ($window->remaining === 0) {
            return null;
        }

        $until = $window->entries->last()?->created_at?->copy()->timezone(DigestSchedule::TIMEZONE)->format('d/m H:i') ?? '—';
        $left = $window->remaining === 1 ? 'queda 1 cambio' : 'quedan '.$window->remaining.' cambios';

        return 'Este resumen cubre los cambios hasta '.$until.'; '.$left.' por enviar en el siguiente resumen.';
    }

    private static function count(int $n, string $singular, string $plural): string
    {
        return $n.' '.($n === 1 ? $singular : $plural);
    }
}
