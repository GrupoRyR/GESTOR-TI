<?php

namespace Tests\Feature\Corrections;

use App\Enums\UserRole;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The contract between the markup of a correction's picture (T28) and the script that enhances it (T29). The behavior
 * itself is tested on a fake DOM in tests/js/correction-image.test.mjs; this guards what that test cannot see: that the
 * hooks the script reads are the ones the views print, that the script loads only where it is needed, and that it stays
 * inside the page's content security policy (`img-src 'self' data:`, no inline script, no `blob:`).
 */
class CorrectionImageScriptContractTest extends TrackerTestCase
{
    private const SCRIPT = 'js/correction-image.js';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function source(string $path): string
    {
        return (string) file_get_contents(resource_path($path));
    }

    private function page(): string
    {
        $this->signInAs(UserRole::Admin);
        $app = TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Gestor Cartera']);
        Correction::factory()->for($app, 'app')->create(['description' => 'Sin imagen todavía']);
        Correction::factory()->for($app, 'app')->withImage()->create(['description' => 'Con imagen']);

        return $this->get(route('apps.show', $app))->assertOk()->getContent();
    }

    /**
     * @return array<string, array{0: string, 1: string}> the selector as the script writes it, and what the views print
     */
    public static function hooks(): array
    {
        return [
            'zone' => ['.t-drop', 'class="t-drop'],
            'small form of an item' => ['.t-img-form', 'class="t-img-form"'],
            'item card' => ['li.t-correction', '<li class="t-correction'],
            'wrapper with the message and the live region' => ['.t-drop-wrap', 't-drop-wrap'],
            'file input' => ['.t-drop__input', 'class="t-drop__input"'],
            'empty view' => ['.t-drop__empty', 'class="t-drop__empty"'],
            'view with a file' => ['.t-drop__file', 'class="t-drop__file"'],
            'sentence' => ['.t-drop__text', 'class="t-drop__text"'],
            'plain sentence' => ['.t-drop__plain', 'class="t-drop__plain"'],
            'fine pointer sentence' => ['.t-drop__fine', 'class="t-drop__fine"'],
            'coarse pointer sentence' => ['.t-drop__coarse', 'class="t-drop__coarse"'],
            'dragging sentence' => ['.t-drop__over', 'class="t-drop__over"'],
            'name of the file' => ['[data-name]', ' data-name>'],
            'size of the file' => ['[data-size]', ' data-size>'],
            'error line' => ['[data-error]', ' data-error'],
            'live region' => ['[data-live]', ' data-live>'],
            'take the file out' => ['[data-clear]', ' data-clear>'],
            'cancel' => ['[data-cancel]', ' data-cancel hidden>'],
            'thumbnail link' => ['[data-lightbox]', ' data-lightbox '],
            'the one dialog' => ['#lightbox', '<dialog class="t-lightbox" id="lightbox"'],
            'viewer picture' => ['.t-lightbox__img', 'class="t-lightbox__img"'],
            'viewer title' => ['.t-lightbox__title', 'class="t-lightbox__title"'],
            'viewer close button' => ['.t-lightbox__close', 't-lightbox__close'],
        ];
    }

    #[DataProvider('hooks')]
    public function test_each_hook_the_script_reads_is_printed_by_the_views(string $selector, string $printed): void
    {
        $this->assertStringContainsString($selector, $this->source(self::SCRIPT), "The script no longer reads $selector: update this contract.");
        $this->assertStringContainsString($printed, $this->page(), "The views do not print what the script reads ($selector).");
    }

    public function test_the_script_is_a_separate_chunk_loaded_only_where_a_zone_or_a_thumbnail_exists(): void
    {
        $header = $this->source('js/header.js');

        $this->assertStringContainsString("document.querySelector('.t-drop, a[data-lightbox]')", $header);
        $this->assertStringContainsString("import('./correction-image.js')", $header);
        // A dynamic import: no page tag names the chunk, so other pages download nothing extra.
        $this->assertStringNotContainsString('correction-image.js', $this->page());
    }

    public function test_the_script_stays_inside_the_content_security_policy(): void
    {
        foreach (['js/correction-image.js', 'js/correction-image-core.js'] as $path) {
            $code = $this->source($path);

            foreach (['createObjectURL', 'blob:', 'innerHTML', 'outerHTML', 'insertAdjacentHTML', 'eval(', 'new Function', 'document.write', '.style.', 'setAttribute(\'style\''] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $code, "$path uses $forbidden, which the page's policy or safety rules do not allow.");
            }
        }

        // The preview is a data URL, which `img-src 'self' data:` already allows.
        $this->assertStringContainsString('readAsDataURL', $this->source(self::SCRIPT));
    }

    public function test_the_messages_the_script_shows_are_the_servers_own(): void
    {
        $core = $this->source('js/correction-image-core.js');

        foreach ([CorrectionImageStore::MESSAGE_MISSING, CorrectionImageStore::MESSAGE_NOT_AN_IMAGE, CorrectionImageStore::MESSAGE_TOO_BIG] as $message) {
            $this->assertStringContainsString($message, $core);
        }
        // The same limit, written the same way: 5 MB.
        $this->assertSame(5 * 1024 * 1024, CorrectionImageStore::MAX_BYTES);
        $this->assertStringContainsString('MAX_BYTES = 5 * 1024 * 1024', $core);
    }
}
