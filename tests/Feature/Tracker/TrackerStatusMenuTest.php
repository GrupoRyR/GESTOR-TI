<?php

namespace Tests\Feature\Tracker;

use App\Enums\UserRole;
use App\Models\TrackedApp;

/**
 * A board card is moved by dragging it: there is no "Mover a…" control. What the drag needs is in the page, in a
 * `hidden` container of POST forms (one per other status, with CSRF, `to` and `from`) that board.js submits on a drop.
 * The route and its rules are covered by TrackerStatusMoveTest; the markup the pointer logic reads, by
 * TrackerCardClickAndDragTest.
 */
class TrackerStatusMenuTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05', array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge([
            'code' => $code,
            'name' => 'Gestor Cartera',
            'status' => 'en_desarrollo',
            'progress' => 40,
        ], $attributes));
    }

    public function test_board_cards_have_no_visible_move_menu(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $html = $this->get('/?view=board')->assertOk()->getContent();

        $this->assertStringNotContainsString('Mover a', $html);
        $this->assertStringNotContainsString('Mover '.$app->code, $html);
        $this->assertStringNotContainsString('t-move__', $html);
        $this->assertStringNotContainsString('class="t-move"', $html);
        // No disclosure on the card: nothing on it opens or closes.
        preg_match('#<li class="t-app".*?</li>#s', $html, $card);
        $this->assertStringNotContainsString('<details', $card[0]);
        $this->assertStringNotContainsString('<summary', $card[0]);
    }

    public function test_board_cards_carry_the_other_statuses_as_hidden_post_forms_with_csrf(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $html = $this->get('/?view=board')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<div class="t-move-forms" hidden>'));
        $this->assertSame(3, substr_count($html, 'action="'.route('apps.status.update', ['app' => $app, 'view' => 'board']).'"'));
        foreach (['pendiente', 'en_pruebas', 'produccion'] as $target) {
            $this->assertStringContainsString('<input type="hidden" name="to" value="'.$target.'">', $html);
        }
        // The current status is not a target.
        $this->assertStringNotContainsString('<input type="hidden" name="to" value="en_desarrollo">', $html);
        $this->assertStringContainsString('<input type="hidden" name="from" value="en_desarrollo">', $html);
        $this->assertSame(3, preg_match_all('#<form method="POST" action="[^"]*/apps/APP-05/estado[^"]*"[^>]*>\s*<input type="hidden" name="_token"#', $html));
        // Nothing to click, tab to or read: the forms have no buttons and no text, and sit inside the hidden container.
        preg_match('#<div class="t-move-forms" hidden>(.*?)</div>#s', $html, $forms);
        $this->assertStringNotContainsString('<button', $forms[1]);
        $this->assertSame('', trim(strip_tags($forms[1])));
    }

    public function test_the_ids_are_unique_and_the_markup_has_no_inline_style(): void
    {
        $this->signInAs(UserRole::Admin);
        $this->makeApp('APP-01');
        $this->makeApp('APP-02');

        $html = $this->get('/?view=board')->assertOk()->getContent();

        preg_match_all('/\sid="([^"]+)"/', $html, $ids);
        $this->assertSame(count($ids[1]), count(array_unique($ids[1])), 'duplicate ids on the board');
        preg_match_all('#<div class="t-move-forms" hidden>.*?</div>#s', $html, $containers);
        $this->assertCount(2, $containers[0]);
        foreach ($containers[0] as $container) {
            $this->assertDoesNotMatchRegularExpression('/\sstyle=/i', $container);
        }
    }

    public function test_readers_and_the_list_view_get_no_move_forms(): void
    {
        $this->makeApp();

        $this->signInAs(UserRole::Reader);
        $html = $this->get('/?view=board')->assertOk()->getContent();
        $this->assertStringNotContainsString('t-move', $html);
        $this->assertStringNotContainsString('name="to"', $html);

        $this->signInAs(UserRole::Admin);
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('t-move', $html);
        $this->assertStringNotContainsString('name="to"', $html);
    }

    public function test_an_owner_gets_move_forms_only_on_their_own_cards(): void
    {
        $owner = $this->signInAs(UserRole::Owner);
        $this->makeApp('APP-01', ['owner_user_id' => $owner->id]);
        $this->makeApp('APP-02');

        $html = $this->get('/?view=board')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<div class="t-move-forms" hidden>'));
        $this->assertStringContainsString('/apps/APP-01/estado', $html);
        $this->assertStringNotContainsString('/apps/APP-02/estado', $html);
    }
}
