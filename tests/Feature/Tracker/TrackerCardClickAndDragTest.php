<?php

namespace Tests\Feature\Tracker;

use App\Enums\UserRole;
use App\Models\TrackedApp;

/**
 * The whole card or row opens the detail (a stretched link, CSS only) and board cards can be dragged to another
 * status (by dragging only: there is no menu). The pointer logic is covered by tests/js; here the markup it relies
 * on: `data-move` only on cards the user may move, the hint only for them, and still exactly one link per app.
 */
class TrackerCardClickAndDragTest extends TrackerTestCase
{
    private function makeApp(string $code, array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge([
            'code' => $code,
            'name' => 'App '.$code,
            'status' => 'en_desarrollo',
            'progress' => 40,
        ], $attributes));
    }

    public function test_every_card_and_row_has_exactly_one_link_to_its_detail(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-01');
        $this->makeApp('APP-02');

        foreach (['/', '/?view=board'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            preg_match_all('#<li class="t-app[ "].*?</li>#s', $html, $entries);
            $this->assertCount(2, $entries[0], $url);
            foreach ($entries[0] as $entry) {
                $this->assertSame(1, preg_match_all('#<a [^>]*class="t-app__link"#', $entry), 'one stretched link per entry in '.$url);
            }
            $this->assertStringContainsString('href="'.route('apps.show', ['app' => $app]), $html);
        }
    }

    public function test_the_link_is_stretched_over_the_card_with_css_and_the_old_move_menu_styles_are_gone(): void
    {
        $css = file_get_contents(resource_path('css/tracker.css'));

        $this->assertMatchesRegularExpression('/\.t-app__link::after\s*\{[^}]*position:\s*absolute;[^}]*inset:\s*0;/s', $css);
        $this->assertMatchesRegularExpression('/\.t-app\s*\{[^}]*position:\s*relative;/s', $css);
        // Cards are moved by dragging only: no menu, so no menu styles left behind.
        $this->assertDoesNotMatchRegularExpression('/\.t-move(?:[^-\w]|__)/', $css);
        // Reduced motion by construction: the drag styles animate nothing.
        $this->assertDoesNotMatchRegularExpression('/\.t-ghost[^{]*\{[^}]*(transition|animation)/s', $css);
    }

    public function test_board_cards_of_whoever_may_move_them_are_draggable_and_the_hint_is_there(): void
    {
        $this->signInAs(UserRole::Admin);
        $this->makeApp('APP-01');
        $this->makeApp('APP-02');

        $html = $this->get('/?view=board')->assertOk()->getContent();

        $this->assertSame(2, preg_match_all('#<li class="t-app" data-app-code="APP-0\d"\s+data-move\s*>#', $html));
        $this->assertSame(1, preg_match_all('#<p class="t-count" data-drag-hint hidden>#', $html));
        $this->assertStringContainsString('Arrastra una tarjeta a otra columna para cambiar su estado.', $html);
        $this->assertStringNotContainsString('Mover a', $html);
        $this->assertStringContainsString('data-view="board"', $html);
    }

    public function test_the_drag_hint_sits_inside_the_glass_filters_panel_not_on_the_photo(): void
    {
        $this->signInAs(UserRole::Admin);
        $this->makeApp('APP-01');

        $html = $this->get('/?view=board')->assertOk()->getContent();

        $panel = strpos($html, 'class="g-sheet t-controls"');
        $hint = strpos($html, 'data-drag-hint');
        $board = strpos($html, 'data-view="board"');
        $this->assertNotFalse($panel);
        $this->assertGreaterThan($panel, $hint);
        $this->assertLessThan($board, $hint);
        // The panel closes right before the board section: the hint is not a loose paragraph above the board.
        $this->assertSame(1, preg_match('#</section>\s*<section aria-labelledby="tablero-titulo" data-view="board">#', $html));
        // It still comes after the count line, inside the panel.
        $this->assertGreaterThan(strpos($html, 'Mostrando'), $hint);
    }

    public function test_readers_and_the_list_view_get_no_drag_markup(): void
    {
        $this->makeApp('APP-01');

        $this->signInAs(UserRole::Reader);
        $html = $this->get('/?view=board')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-move', $html);
        $this->assertStringNotContainsString('data-drag-hint', $html);
        // Still a clickable card for them.
        $this->assertStringContainsString('t-app__link', $html);

        $this->signInAs(UserRole::Admin);
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-move', $html);
        $this->assertStringNotContainsString('data-drag-hint', $html);
    }

    public function test_an_owner_can_drag_only_their_own_cards_and_gets_the_hint(): void
    {
        $owner = $this->signInAs(UserRole::Owner);
        $this->makeApp('APP-01', ['owner_user_id' => $owner->id]);
        $this->makeApp('APP-02');

        $html = $this->get('/?view=board')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-move'));
        $this->assertMatchesRegularExpression('#data-app-code="APP-01"\s+data-move\s*>#', $html);
        $this->assertDoesNotMatchRegularExpression('#data-app-code="APP-02"\s+data-move#', $html);
        $this->assertStringContainsString('data-drag-hint', $html);
    }

    public function test_an_owner_without_cards_of_their_own_gets_no_hint(): void
    {
        $this->signInAs(UserRole::Owner);
        $this->makeApp('APP-02');

        $html = $this->get('/?view=board')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-move', $html);
        $this->assertStringNotContainsString('data-drag-hint', $html);
    }

    public function test_the_drag_markup_has_no_inline_style_and_the_script_chunk_loads_only_on_the_board(): void
    {
        $this->signInAs(UserRole::Admin);
        $this->makeApp('APP-01');

        $html = $this->get('/?view=board')->assertOk()->getContent();
        preg_match_all('#<li class="t-app".*?</li>#s', $html, $entries);
        foreach ($entries[0] as $entry) {
            $this->assertDoesNotMatchRegularExpression('/\sstyle=/i', $entry);
        }
        $this->assertDoesNotMatchRegularExpression('/<p[^>]*data-drag-hint[^>]*\sstyle=/i', $html);

        // board.js is a dynamic import from header.js (its own chunk), so no page tag names it.
        $this->assertStringNotContainsString('board.js', $html);
        $header = file_get_contents(resource_path('js/header.js'));
        $this->assertStringContainsString("document.querySelector('[data-view=\"board\"] [data-move]')", $header);
        $this->assertStringContainsString("import('./board.js')", $header);
    }
}
