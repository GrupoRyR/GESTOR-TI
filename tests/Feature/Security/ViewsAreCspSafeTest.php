<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Regression net for the Content-Security-Policy: it allows no inline style and no inline event handler, only
 * nonce-carrying inline scripts and no script from another origin. Any view that adds one fails here, naming the file
 * and line, instead of silently breaking in the browser.
 *
 * The e-mail views (resources/views/emails) are excluded on purpose: they are never served over HTTP by this app (Graph
 * sends them), mail clients ignore CSP, and they must keep their inline styles to render in Outlook and Gmail.
 *
 * Tag patterns run on the view with its Blade expressions blanked out (a `>` in `{{ $a->b }}` must not end a tag early);
 * the fixtures at the bottom prove that each pattern catches the spelling it exists for.
 */
class ViewsAreCspSafeTest extends TestCase
{
    private const SCRIPT_TAG = '/<script\b[^>]*>/i';

    private const STYLE_ELEMENT = '/<style\b/i';

    /** Any attribute whose name ends in `style` (`style=`, `:style=`, `x-bind:style=`), quoted or not, even glued to the previous attribute. */
    private const STYLE_ATTRIBUTE = '/[\s:\w"\'\/-]style\s*=/i';

    /** The Blade directive `@style(...)`, which prints a `style=""` attribute. Read on the raw view (blanking would hide it). */
    private const STYLE_DIRECTIVE = '/@style\s*\(/i';

    /** A `'style'` array key or argument: `$attributes->merge(['style' => ...])`, `'style' =>`, `->get('style')`. Read on the raw view. */
    private const STYLE_KEY = '/[\'"]style[\'"]/i';

    private const EVENT_HANDLER = '/<[a-z][^>]*\son[a-z]+\s*=/is';

    private const JAVASCRIPT_URL = '/javascript\s*:/i';

    /** A script loaded from another origin (`https://`, `http://` or protocol-relative `//`): script-src allows 'self' only. */
    private const EXTERNAL_SCRIPT = '/<script\b[^>]*\bsrc\s*=\s*["\']?\s*(?:https?:)?\/\//is';

    /** The Blade spans that may hold a `>` (`$a->b`) or a quote: `{{ }}`, `{!! !!}`, `@directive(...)` with balanced parentheses. */
    private const BLADE_SPAN = '/\{\{.*?\}\}|\{!!.*?!!\}|@(?!nonce\b)\w+[ \t]*(\((?:[^()]++|(?1))*\))/s';

    /** @return list<array{string, string}> [relative path, contents] of every web view */
    private function views(): array
    {
        $views = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());

            if (str_starts_with($relative, 'emails/') || ! str_ends_with($relative, '.php')) {
                continue;
            }

            $views[] = [$relative, $file->getContents()];
        }

        $this->assertGreaterThan(20, count($views), 'The scan found suspiciously few views.');

        return $views;
    }

    /**
     * The same text with every Blade expression and directive call blanked out (same length, newlines kept, so offsets and
     * line numbers hold). A `>` inside `{{ $a->b }}` would otherwise end a tag early and hide what follows; `@nonce` is
     * kept because the scripts check for it.
     */
    private function withoutBladeSpans(string $contents): string
    {
        return (string) preg_replace_callback(
            self::BLADE_SPAN,
            fn (array $match) => preg_replace('/[^\r\n]/', '_', $match[0]),
            $contents,
        );
    }

    /**
     * "line: match" for every match of the pattern in one text, over the whole text so a tag split across lines is still seen.
     * Tag patterns run on the text without its Blade spans; `$raw` runs the pattern on the text as written.
     *
     * @return list<string>
     */
    private function matchesIn(string $pattern, string $contents, ?callable $except = null, bool $raw = false): array
    {
        $scanned = $raw ? $contents : $this->withoutBladeSpans($contents);
        preg_match_all($pattern, $scanned, $matches, PREG_OFFSET_CAPTURE);

        $found = [];

        foreach ($matches[0] as [$text, $offset]) {
            $original = substr($contents, $offset, strlen($text));

            if ($except === null || ! $except($original, $text)) {
                $line = substr_count($contents, "\n", 0, $offset) + 1;
                $found[] = $line.': '.trim((string) preg_replace('/\s+/', ' ', $original));
            }
        }

        return $found;
    }

    /**
     * "file:line: match" for every match of the pattern in every view.
     *
     * @return list<string>
     */
    private function offenders(string $pattern, ?callable $except = null, bool $raw = false): array
    {
        $found = [];

        foreach ($this->views() as [$path, $contents]) {
            foreach ($this->matchesIn($pattern, $contents, $except, $raw) as $match) {
                $found[] = $path.':'.$match;
            }
        }

        return $found;
    }

    /** An inline script is fine only with the nonce directive written outside any Blade expression, or when it loads a file. */
    private function scriptIsAllowed(string $original, string $scanned): bool
    {
        return str_contains($scanned, '@nonce') || preg_match('/\bsrc=/i', $scanned) === 1;
    }

    public function test_every_inline_script_carries_the_nonce(): void
    {
        $offenders = $this->offenders(self::SCRIPT_TAG, $this->scriptIsAllowed(...));

        $this->assertSame([], $offenders, "Inline <script> without @nonce:\n".implode("\n", $offenders));
    }

    public function test_no_view_loads_a_script_from_another_origin(): void
    {
        $offenders = $this->offenders(self::EXTERNAL_SCRIPT);

        $this->assertSame([], $offenders, "script-src allows 'self' only:\n".implode("\n", $offenders));
    }

    public function test_no_view_has_a_style_element(): void
    {
        $offenders = $this->offenders(self::STYLE_ELEMENT);

        $this->assertSame([], $offenders, "<style> is blocked by style-src 'self':\n".implode("\n", $offenders));
    }

    public function test_no_view_has_an_inline_style_attribute_in_any_spelling(): void
    {
        $offenders = array_merge(
            $this->offenders(self::STYLE_ATTRIBUTE),
            $this->offenders(self::STYLE_DIRECTIVE, raw: true),
            $this->offenders(self::STYLE_KEY, raw: true),
        );

        $this->assertSame([], $offenders, "style=\"\", :style, x-bind:style, @style and a 'style' component attribute are blocked by the CSP; use a class:\n".implode("\n", $offenders));
    }

    public function test_no_view_has_an_inline_event_handler_or_javascript_url(): void
    {
        $offenders = array_merge($this->offenders(self::EVENT_HANDLER), $this->offenders(self::JAVASCRIPT_URL));

        $this->assertSame([], $offenders, "Inline handlers are blocked by the CSP:\n".implode("\n", $offenders));
    }

    public function test_no_view_prints_unescaped_output(): void
    {
        $offenders = $this->offenders('/\{!!/', raw: true);

        $this->assertSame([], $offenders, "Use {{ }} only:\n".implode("\n", $offenders));
    }

    public function test_the_stylesheet_lists_every_progress_bar_width_class(): void
    {
        // Blade builds `w-[37%]` at runtime, which Tailwind cannot see; the safelist keeps the bars from collapsing to 0.
        $css = (string) file_get_contents(resource_path('css/tracker.css'));

        $this->assertStringContainsString('@source inline("w-[{0..100}%]");', $css);
    }

    /** @return list<int> the percentages from 0 to 100 whose `.w-[N%]` rule is missing from the stylesheet */
    private function missingWidthClasses(string $builtCss): array
    {
        return array_values(array_filter(range(0, 100), fn (int $percent) => ! str_contains($builtCss, '.w-\\['.$percent.'\\%\\]')));
    }

    public function test_the_built_stylesheet_contains_every_progress_bar_width_class(): void
    {
        $manifestPath = public_path('build/manifest.json');

        if (! is_file($manifestPath)) {
            $this->markTestSkipped('public/build/manifest.json does not exist: run `npm run build` to check that the built CSS holds the 101 w-[N%] classes.');
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
        $files = [];

        foreach ($manifest as $entry) {
            foreach ([...($entry['css'] ?? []), $entry['file'] ?? ''] as $file) {
                if (str_ends_with((string) $file, '.css')) {
                    $files[$file] = public_path('build/'.$file);
                }
            }
        }

        $this->assertNotEmpty($files, 'The manifest lists no CSS file.');

        $css = '';
        foreach ($files as $file => $path) {
            $this->assertFileExists($path, "The manifest names {$file} but the file is missing: rebuild with `npm run build`.");
            $css .= file_get_contents($path);
        }

        $this->assertSame([], $this->missingWidthClasses($css), 'The built CSS lacks these progress-bar widths (a stale build, or the @source inline safelist stopped working); rebuild with `npm run build`.');
    }

    public function test_the_built_css_check_detects_a_missing_width_class(): void
    {
        $css = implode('', array_map(fn (int $percent) => '.w-\\['.$percent.'\\%\\]{width:'.$percent.'%}', range(0, 100)));

        $this->assertSame([], $this->missingWidthClasses($css));
        $this->assertSame([37], $this->missingWidthClasses(str_replace('.w-\\[37\\%\\]{width:37%}', '', $css)));
        $this->assertSame(range(0, 100), $this->missingWidthClasses('.w-full{width:100%}'));
    }

    public function test_the_scan_patterns_detect_what_they_exist_to_catch(): void
    {
        // Guards the guard: each pattern must match the shapes it is for, and leave harmless markup alone.
        $this->assertSame(1, preg_match(self::SCRIPT_TAG, '<script>alert(1)</script>'));
        $this->assertSame(1, preg_match(self::STYLE_ELEMENT, '<STYLE>a{}</STYLE>'));
        $this->assertSame(1, preg_match(self::STYLE_ATTRIBUTE, '<i style="width: 3%">'));
        $this->assertSame(1, preg_match(self::STYLE_ATTRIBUTE, "<i\n    style='width: 3%'>"));
        $this->assertSame(1, preg_match(self::EVENT_HANDLER, '<a href="#" onclick="x()">'));
        $this->assertSame(1, preg_match(self::EVENT_HANDLER, "<img\n src=x\n onerror=1>"));
        $this->assertSame(1, preg_match(self::JAVASCRIPT_URL, '<a href="javascript:void(0)">'));
        $this->assertSame(0, preg_match(self::EVENT_HANDLER, '<input type="text" name="content" data-one="1">'));
        $this->assertSame(0, preg_match(self::STYLE_ATTRIBUTE, '<p class="restyle">'));
    }

    /** @return array<string, array{string, string, bool}> [pattern, view fragment that must be reported, raw] */
    public static function blindSpots(): array
    {
        return [
            'x-bind:style' => [self::STYLE_ATTRIBUTE, '<div x-bind:style="{ width: w }"></div>', false],
            ':style shorthand' => [self::STYLE_ATTRIBUTE, '<div :style="{ width: w }"></div>', false],
            'v-bind:style' => [self::STYLE_ATTRIBUTE, '<div v-bind:style="s"></div>', false],
            'wire:style' => [self::STYLE_ATTRIBUTE, '<div wire:style="s"></div>', false],
            'unquoted style' => [self::STYLE_ATTRIBUTE, '<i style=width:3%>', false],
            'unquoted style with a space' => [self::STYLE_ATTRIBUTE, '<i style = width:3%>', false],
            'style glued to the previous attribute' => [self::STYLE_ATTRIBUTE, '<i class="a"style="width:3%">', false],
            'style on a component' => [self::STYLE_ATTRIBUTE, '<x-card style="color: red">', false],
            'style behind a Blade expression' => [self::STYLE_ATTRIBUTE, '<i title="{{ $a->b }}" style="width:3%">', false],
            '@style directive' => [self::STYLE_DIRECTIVE, "<div @style(['width: 3%' => \$show])></div>", true],
            '@style directive with a space' => [self::STYLE_DIRECTIVE, '<div @style (["color: red"])></div>', true],
            'attributes merge with a style key' => [self::STYLE_KEY, "<div {{ \$attributes->merge(['class' => 'a', 'style' => 'width: 3%']) }}></div>", true],
            'a style array key' => [self::STYLE_KEY, "@php \$extra = [\"style\" => 'x']; @endphp", true],
            'script from https' => [self::EXTERNAL_SCRIPT, '<script src="https://cdn.example.com/a.js"></script>', false],
            'script from http' => [self::EXTERNAL_SCRIPT, "<script defer src='http://cdn.example.com/a.js'></script>", false],
            'script protocol-relative' => [self::EXTERNAL_SCRIPT, '<script src="//cdn.example.com/a.js"></script>', false],
            'script unquoted external' => [self::EXTERNAL_SCRIPT, '<script src=https://cdn.example.com/a.js></script>', false],
            'script behind a Blade expression' => [self::EXTERNAL_SCRIPT, '<script data-x="{{ $a->b }}" src="https://cdn.example.com/a.js"></script>', false],
            'event handler behind a Blade expression' => [self::EVENT_HANDLER, '<img alt="{{ $photo->caption }}" onerror="x()">', false],
            'event handler behind a directive call' => [self::EVENT_HANDLER, "<img @class(['a' => \$b->c]) onerror=\"x()\">", false],
            'inline script whose nonce is only text inside an expression' => [self::SCRIPT_TAG, "<script data-x=\"{{ '@nonce' }}\">alert(1)</script>", false],
        ];
    }

    #[DataProvider('blindSpots')]
    public function test_the_extended_patterns_catch_each_blind_spot(string $pattern, string $fragment, bool $raw): void
    {
        $except = $pattern === self::SCRIPT_TAG ? $this->scriptIsAllowed(...) : null;

        $this->assertNotSame([], $this->matchesIn($pattern, "<main>\n".$fragment."\n</main>", $except, $raw), "Not caught: {$fragment}");
    }

    /** @return array<string, array{string, string, bool}> [pattern, harmless fragment that must not be reported, raw] */
    public static function harmless(): array
    {
        return [
            'a class with style in its name' => [self::STYLE_ATTRIBUTE, '<p class="restyle font-style">', false],
            'a data attribute about styles' => [self::STYLE_ATTRIBUTE, '<p data-restyle-count="3">', false],
            'a PHP variable named style' => [self::STYLE_ATTRIBUTE, "@php \$style = 'x'; @endphp", false],
            'an arrow property named style' => [self::STYLE_ATTRIBUTE, '{{ $theme->style = 1 }}', false],
            'the word style in text' => [self::STYLE_ATTRIBUTE, '<p>El estilo (style) del botón</p>', false],
            'a same-origin script' => [self::EXTERNAL_SCRIPT, '<script src="/build/assets/app.js"></script>', false],
            'a script from asset()' => [self::EXTERNAL_SCRIPT, "<script src=\"{{ asset('js/app.js') }}\"></script>", false],
            'a nonce script with an arrow in an expression' => [self::SCRIPT_TAG, '<script data-id="{{ $a->b }}" @nonce>1</script>', false],
            'a nonce script written as a call' => [self::SCRIPT_TAG, '<script @nonce() data-id="{{ $a->b }}">1</script>', false],
            'a script that loads a file' => [self::SCRIPT_TAG, '<script type="module" src="{{ $url->path }}"></script>', false],
            'a harmless element with an expression' => [self::EVENT_HANDLER, '<img alt="{{ $photo->caption }}" class="a">', false],
            'a style word without quotes' => [self::STYLE_KEY, '<p class="restyle">Style</p>', true],
        ];
    }

    #[DataProvider('harmless')]
    public function test_the_extended_patterns_leave_harmless_markup_alone(string $pattern, string $fragment, bool $raw): void
    {
        $except = $pattern === self::SCRIPT_TAG ? $this->scriptIsAllowed(...) : null;

        $this->assertSame([], $this->matchesIn($pattern, "<main>\n".$fragment."\n</main>", $except, $raw), "Wrongly reported: {$fragment}");
    }

    public function test_a_report_names_the_line_of_the_original_view(): void
    {
        $view = "<main>\n<p class=\"{{ \$a->b }}\">\n</p>\n<div\n  :style=\"s\"></div>\n</main>";

        $this->assertSame(['5: :style='], $this->matchesIn(self::STYLE_ATTRIBUTE, $view));
    }
}
