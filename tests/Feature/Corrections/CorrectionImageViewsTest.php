<?php

namespace Tests\Feature\Corrections;

use App\Enums\UserRole;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The picture of a correction on the detail page (T28): the drop zone of the add form, the collapsed "Ver imagen"
 * button with its thumbnail, who gets "Cambiar imagen", "Quitar imagen…" and "+ Agregar imagen", and the one full-screen
 * dialog. Everything here works without JavaScript (the file picker and a plain link); paste, drag and the in-page
 * viewer are a later enhancement, so the dialog is only markup that stays closed.
 */
class CorrectionImageViewsTest extends TrackerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function makeApp(string $code = 'APP-05'): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => $code, 'name' => 'Gestor Cartera']);
    }

    private function page(TrackedApp $app, bool $followRedirects = false): string
    {
        $request = $followRedirects ? $this->followingRedirects() : $this;

        return $request->get(route('apps.show', $app))->assertOk()->getContent();
    }

    private function section(string $html): string
    {
        $this->assertSame(1, preg_match('/<section id="correcciones".*?<\/section>/s', $html, $match), 'Corrections section not found.');

        return $match[0];
    }

    /** The markup of one item (`<li class="t-correction ...">`), found by its description. */
    private function item(string $section, string $description): string
    {
        foreach (preg_split('/(?=<li class="t-correction)/', $section) ?: [] as $chunk) {
            if (str_starts_with($chunk, '<li class="t-correction') && str_contains($chunk, $description)) {
                return (string) strstr($chunk, '</li>', true);
            }
        }
        $this->fail("Item '$description' not found.");
    }

    private function png(string $name = 'captura.png'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 40, 30);
    }

    public function test_the_add_form_is_multipart_and_has_the_drop_zone_with_the_file_input(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $section = $this->section($this->page($app));

        $this->assertMatchesRegularExpression('/<form method="POST" action="'.preg_quote(route('apps.corrections.store', $app), '/').'" class="t-comment-form" enctype="multipart\/form-data">/', $section);
        $this->assertStringContainsString('Imagen (opcional)', $section);
        $this->assertSame(1, preg_match('/<input type="file" name="image" accept="image\/png,image\/jpeg,image\/webp"[^>]*>/', $section));
        $this->assertStringContainsString('class="t-drop"', $section);
        $this->assertStringContainsString('PNG, JPG o WebP · máximo 5 MB · una imagen por corrección.', $section);
        // The approved JS-only wording is there for the script to reveal; what a plain page shows is "Elegir archivo".
        $this->assertMatchesRegularExpression('/<span class="t-drop__fine" hidden>Pega con Ctrl\+V, arrastra una imagen aquí o elige un archivo\.<\/span>/', $section);
        $this->assertMatchesRegularExpression('/<span class="t-drop__coarse" hidden>/', $section);
        $this->assertMatchesRegularExpression('/<span class="t-drop__plain">Elige una imagen de tu equipo\.<\/span>/', $section);
        $this->assertStringContainsString('Elegir archivo', $section);
        // The state of the zone that only a script drives starts hidden, so it is inert without JavaScript.
        $this->assertMatchesRegularExpression('/<div class="t-drop__file" hidden>/', $section);
        $this->assertDoesNotMatchRegularExpression('/<img[^>]*\ssrc=""/', $section);
    }

    public function test_a_refused_image_in_the_add_form_opens_it_again_with_the_error_inside_the_zone(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.corrections.store', $app), [
            'description' => 'Con imagen mala',
            'kind' => Correction::KIND_CORRECTION,
            'image' => UploadedFile::fake()->create('notas.gif', 10, 'image/gif'),
        ])->assertRedirect();

        // No assertSessionHasErrors() here: it consumes the flashed errors the page must show.
        $section = $this->section($this->page($app));

        $this->assertMatchesRegularExpression('/<details id="agregar-correccion" class="t-add" open>/', $section);
        $this->assertSame(1, preg_match('/<div class="t-drop is-error"/', $section));
        $this->assertSame(1, preg_match('/<p class="t-error" role="alert" data-error>'.preg_quote(CorrectionImageStore::MESSAGE_NOT_AN_IMAGE, '/').'<\/p>/', $section));
        $this->assertStringContainsString('Con imagen mala', $section); // the text the person typed is kept
    }

    public function test_an_item_with_a_picture_shows_a_collapsed_view_button_and_a_lazy_thumbnail_link(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->withImage()->create(['description' => 'Cambiar el logo']);
        $url = route('apps.corrections.image.show', [$app, $correction->id]);

        $item = $this->item($this->section($this->page($app)), 'Cambiar el logo');

        // A native disclosure, closed by default (no `open`).
        $this->assertMatchesRegularExpression('/<details class="t-img-view">\s*<summary class="t-link t-img-view__sum[^"]*">/', $item);
        $this->assertStringContainsString('<span class="t-img-view__show">Ver imagen</span>', $item);
        $this->assertStringContainsString('<span class="t-img-view__hide">Ocultar imagen</span>', $item);
        $this->assertStringContainsString('<span class="sr-only"> de: Cambiar el logo</span>', $item);
        // The thumbnail is a plain link to the authenticated route that opens in a new tab: that is the no-JS behavior.
        $this->assertMatchesRegularExpression('/<a class="t-thumb__link" href="'.preg_quote($url, '/').'" target="_blank" rel="noopener" data-lightbox[^>]*>/', $item);
        $this->assertMatchesRegularExpression('/<img class="t-thumb__img" loading="lazy" src="'.preg_quote($url, '/').'" alt="Imagen adjunta a: Cambiar el logo">/', $item);
        // Never the file name or the private path.
        $this->assertStringNotContainsString((string) $correction->image_path, $item);
    }

    public function test_an_editor_gets_change_and_remove_in_the_more_menu_for_a_pending_item_with_a_picture(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->withImage()->create(['description' => 'Cambiar el logo']);

        $item = $this->item($this->section($this->page($app)), 'Cambiar el logo');

        $this->assertSame(1, preg_match('/<details class="t-more">.*?<div class="t-more__body">(.*)<\/div>\s*<\/details>/s', $item, $more));
        $menu = $more[1];
        // "Cambiar imagen": its own small multipart form to the attach-or-replace route.
        $this->assertMatchesRegularExpression('/<summary class="g-btn[^"]*">Cambiar imagen<span class="sr-only">: Cambiar el logo<\/span><\/summary>/', $menu);
        $this->assertMatchesRegularExpression('/<form method="POST" action="'.preg_quote(route('apps.corrections.image.store', [$app, $correction->id]), '/').'" enctype="multipart\/form-data" class="t-img-form">/', $menu);
        $this->assertStringContainsString('Subir imagen', $menu);
        // "Quitar imagen…": a two-step confirmation with buttons that say what they do.
        $this->assertMatchesRegularExpression('/<summary class="g-btn t-danger[^"]*">Quitar imagen…<span class="sr-only">: Cambiar el logo<\/span><\/summary>/', $menu);
        $this->assertMatchesRegularExpression('/<form method="POST" action="'.preg_quote(route('apps.corrections.image.destroy', [$app, $correction->id]), '/').'" class="t-confirm">\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="_method" value="DELETE">/', $menu);
        $this->assertStringContainsString('¿Quitar la imagen de «Cambiar el logo»? No se puede deshacer.', $menu);
        $this->assertMatchesRegularExpression('/<button type="submit" class="g-btn t-danger">Quitar imagen/', $menu);
        $this->assertStringContainsString('data-cancel hidden>Conservar</button>', $menu);
        // The delete of the whole correction is not in this menu any more: it is the trash icon next to it.
        $this->assertStringNotContainsString('apps.corrections.destroy', $menu);
        $this->assertStringContainsString('action="'.route('apps.corrections.destroy', [$app, $correction->id]).'"', $item);
        // No add control when it already has a picture.
        $this->assertStringNotContainsString('t-img-add', $item);
    }

    public function test_an_editor_gets_a_compact_add_image_control_for_a_pending_item_without_a_picture(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Sin imagen']);

        $item = $this->item($this->section($this->page($app)), 'Sin imagen');

        $this->assertMatchesRegularExpression('/<details class="t-img-add">\s*<summary class="t-link[^"]*"><span aria-hidden="true">\+&nbsp;<\/span>Agregar imagen<span class="sr-only"> a: Sin imagen<\/span><\/summary>/', $item);
        $this->assertStringContainsString('action="'.route('apps.corrections.image.store', [$app, $correction->id]).'"', $item);
        $this->assertSame(1, preg_match('/<input type="file" name="image" accept="image\/png,image\/jpeg,image\/webp"/', $item));
        $this->assertStringNotContainsString('t-img-view', $item);
        $this->assertStringNotContainsString('Cambiar imagen', $item);
        $this->assertStringNotContainsString('Quitar imagen', $item);
        // The card holds the small form a dragged file will be put in (the script finds the drop target by it).
        $this->assertStringContainsString('class="t-img-form"', $item);
    }

    public function test_a_done_item_shows_the_picture_read_only_and_no_controls(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->done()->withImage()->create(['description' => 'Hecha con imagen']);
        Correction::factory()->for($app, 'app')->done()->create(['description' => 'Hecha sin imagen']);

        $section = $this->section($this->page($app));
        $withImage = $this->item($section, 'Hecha con imagen');
        $without = $this->item($section, 'Hecha sin imagen');

        $this->assertStringContainsString('Ver imagen', $withImage);
        $this->assertStringContainsString('t-thumb__link', $withImage);
        foreach ([$withImage, $without] as $done) {
            $this->assertStringNotContainsString('Cambiar imagen', $done);
            $this->assertStringNotContainsString('Quitar imagen', $done);
            $this->assertStringNotContainsString('Agregar imagen', $done);
            $this->assertStringNotContainsString('t-img-add', $done);
            $this->assertStringNotContainsString('enctype=', $done);
            $this->assertStringNotContainsString('type="file"', $done);
            $this->assertStringNotContainsString('t-img-form', $done);
        }
        $this->assertStringNotContainsString('Ver imagen', $without);
    }

    public function test_a_reader_sees_the_view_button_and_no_controls_at_all(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->withImage()->create(['description' => 'Con imagen']);
        Correction::factory()->for($app, 'app')->create(['description' => 'Sin imagen']);

        $section = $this->section($this->page($app));

        $with = $this->item($section, 'Con imagen');
        $this->assertStringContainsString('Ver imagen', $with);
        $this->assertStringContainsString('t-thumb__link', $with);
        $this->assertStringNotContainsString('Agregar imagen', $section);
        $this->assertStringNotContainsString('Cambiar imagen', $section);
        $this->assertStringNotContainsString('Quitar imagen', $section);
        $this->assertStringNotContainsString('<form', $section);
        $this->assertStringNotContainsString('<button', $section);
        $this->assertStringNotContainsString('type="file"', $section);
    }

    public function test_the_full_screen_dialog_is_on_the_page_once_and_only_when_some_correction_has_a_picture(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Sin imagen']);

        $this->assertStringNotContainsString('<dialog class="t-lightbox"', $this->page($app));

        Correction::factory()->for($app, 'app')->withImage()->create(['description' => 'Con imagen uno']);
        Correction::factory()->for($app, 'app')->done()->withImage()->create(['description' => 'Con imagen dos']);
        $html = $this->page($app);

        $this->assertSame(1, substr_count($html, '<dialog class="t-lightbox"'));
        $this->assertSame(1, preg_match('/<dialog class="t-lightbox" id="lightbox" aria-labelledby="lightbox-title">(.*?)<\/dialog>/s', $html, $dialog));
        $this->assertStringContainsString('<form method="dialog" class="t-lightbox__bar">', $dialog[1]);
        $this->assertStringContainsString('<p class="t-lightbox__title" id="lightbox-title">Imagen adjunta</p>', $dialog[1]);
        $this->assertMatchesRegularExpression('/<button type="submit" class="g-btn t-lightbox__close">.*?Cerrar<span class="sr-only"> la imagen<\/span><\/button>/s', $dialog[1]);
        $this->assertStringContainsString('<img class="t-lightbox__img" alt="">', $dialog[1]);
        // It is not part of the corrections section (a reader's section has no <form> or <button>).
        $this->assertStringNotContainsString('<dialog', $this->section($html));
    }

    public function test_the_result_of_an_image_action_shows_inside_the_card_with_no_undo(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo']);

        $this->post(route('apps.corrections.image.store', [$app, $correction->id]), ['image' => $this->png()])->assertRedirect();
        $section = $this->section($this->page($app));

        $this->assertMatchesRegularExpression('/<div class="t-flash" role="status">\s*<span>Imagen agregada\.<\/span>\s*<\/div>/', $section);
        $this->assertStringNotContainsString('Deshacer', $section);
    }

    public function test_a_refused_picture_for_an_existing_item_shows_its_error_at_the_top_of_the_card(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo']);

        $this->post(route('apps.corrections.image.store', [$app, $correction->id]), [
            'image' => UploadedFile::fake()->create('notas.gif', 10, 'image/gif'),
        ])->assertRedirect();
        $section = $this->section($this->page($app));

        $this->assertSame(1, preg_match('/<p role="alert" class="t-error">'.preg_quote(CorrectionImageStore::MESSAGE_NOT_AN_IMAGE, '/').'<\/p>/', $section));
        // It is not the add form's error: that form stays folded.
        $this->assertMatchesRegularExpression('/<details id="agregar-correccion" class="t-add">/', $section);
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_pictures(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->get(route('apps.show', $app))->assertOk(); // warm-up: the acting user caches its company

        Correction::factory()->for($app, 'app')->withImage()->count(2)->create();
        $few = $this->queries($app);
        Correction::factory()->for($app, 'app')->withImage()->count(15)->create();
        Correction::factory()->for($app, 'app')->done()->withImage()->count(5)->create();
        $many = $this->queries($app);

        $this->assertSame($few, $many, "Query count grew with the pictures ($few vs $many): N+1.");
    }

    private function queries(TrackedApp $app): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('apps.show', $app))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
