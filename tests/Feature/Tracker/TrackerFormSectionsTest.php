<?php

namespace Tests\Feature\Tracker;

use App\Enums\PriorityTier;
use App\Enums\UserRole;
use App\Models\TrackedApp;

/**
 * The create/edit form folds what is rarely changed (T24): "Detalle" and "Priorización" are native <details> that
 * open by themselves when one of their fields was refused, so the link of the error summary lands on a visible
 * field. "Identificación" and "Avance y responsable" stay open.
 */
class TrackerFormSectionsTest extends TrackerTestCase
{
    private function makeApp(array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge(['code' => 'APP-05', 'name' => 'Panel'], $attributes));
    }

    /** The attributes after `class="t-sec"` of the <details> with this id, or null when it is not on the page. */
    private function sectionAttributes(string $html, string $id): ?string
    {
        return preg_match('/<details id="'.$id.'" class="t-sec"([^>]*)>/', $html, $match) === 1 ? $match[1] : null;
    }

    private function isOpen(string $html, string $id): bool
    {
        return str_contains((string) $this->sectionAttributes($html, $id), 'open');
    }

    public function test_an_admin_sees_two_folded_sections_and_two_open_groups(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, '<details id="seccion-'));
        $this->assertNotNull($this->sectionAttributes($html, 'seccion-detalle'));
        $this->assertNotNull($this->sectionAttributes($html, 'seccion-priorizacion'));
        $this->assertFalse($this->isOpen($html, 'seccion-detalle'));
        $this->assertFalse($this->isOpen($html, 'seccion-priorizacion'));

        // The two groups that stay open come before the first fold and are not inside one.
        $beforeFolds = substr($html, 0, strpos($html, '<details id="seccion-detalle"'));
        $this->assertStringContainsString('<legend class="t-form__legend">Identificación</legend>', $beforeFolds);
        $this->assertStringContainsString('<legend class="t-form__legend">Avance y responsable</legend>', $beforeFolds);
        foreach (['campo-name', 'campo-origin', 'campo-status', 'campo-progress', 'campo-owner_name', 'campo-areas'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $beforeFolds);
        }
    }

    public function test_the_folded_fields_are_still_part_of_the_form(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();

        $folds = substr($html, strpos($html, '<details id="seccion-detalle"'));
        foreach (['campo-description', 'campo-next_step', 'campo-expected_impact', 'campo-risk_governance', 'campo-priority_rank', 'campo-priority_tier', 'campo-owner_user_id'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $folds);
        }
        // A fold only hides: the sections are inside the one form, whose last submit button is the visible one.
        $this->assertSame(1, substr_count($html, '<form method="POST" action="'.route('apps.update', $app).'"'));
    }

    public function test_a_gerencia_user_gets_the_priority_fold_and_an_owner_user_only_the_detail_fold(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();
        $this->assertNotNull($this->sectionAttributes($html, 'seccion-priorizacion'));
        $this->assertStringContainsString('id="campo-priority_rank"', $html);
        $this->assertStringNotContainsString('id="campo-owner_user_id"', $html);

        $owner = $this->signInAs(UserRole::Owner);
        $mine = $this->makeApp(['code' => 'APP-06', 'owner_user_id' => $owner->id]);
        $html = $this->get(route('apps.edit', $mine))->assertOk()->getContent();
        $this->assertNotNull($this->sectionAttributes($html, 'seccion-detalle'));
        $this->assertNull($this->sectionAttributes($html, 'seccion-priorizacion'));
        $this->assertStringNotContainsString('Priorización', $html);
    }

    public function test_the_summaries_say_what_is_inside(): void
    {
        $this->signInAs(UserRole::Admin);
        $ranked = $this->makeApp(['priority_rank' => 3, 'priority_tier' => PriorityTier::Corto]);

        $html = $this->get(route('apps.edit', $ranked))->assertOk()->getContent();

        $this->assertStringContainsString('Descripción, siguiente paso, impacto y riesgo', $html);
        $this->assertStringContainsString('Puesto #3 · '.PriorityTier::Corto->label(), $html);

        $unranked = $this->makeApp(['code' => 'APP-07']);
        $html = $this->get(route('apps.edit', $unranked))->assertOk()->getContent();
        $this->assertStringContainsString('Sin priorizar', $html);
    }

    public function test_each_fold_has_a_summary_row_and_a_labelled_group_inside(): void
    {
        $this->signInAs(UserRole::Admin);
        $html = $this->get(route('apps.edit', $this->makeApp()))->assertOk()->getContent();

        foreach (['detalle' => 'Detalle', 'priorizacion' => 'Priorización'] as $id => $title) {
            $this->assertMatchesRegularExpression(
                '/<details id="seccion-'.$id.'" class="t-sec"[^>]*>\s*<summary class="t-sec__sum">\s*<span class="t-sec__title">'.$title.'<\/span>/',
                $html,
            );
            // The group keeps its legend for screen readers (the summary is the visible title).
            $this->assertMatchesRegularExpression(
                '/<fieldset class="t-form__group t-sec__body">\s*<legend class="sr-only">'.$title.'<\/legend>/',
                $html,
            );
        }
    }

    public function test_a_refused_detail_field_opens_the_detail_fold_only(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $html = $this->followingRedirects()
            ->from(route('apps.edit', $app))
            ->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['description' => str_repeat('a', 5001)]))
            ->getContent();

        $this->assertTrue($this->isOpen($html, 'seccion-detalle'));
        $this->assertFalse($this->isOpen($html, 'seccion-priorizacion'));
        // The error summary links to a field that is on the page, now inside an open fold.
        $this->assertStringContainsString('href="#campo-description"', $html);
        $this->assertStringContainsString('id="campo-description"', $html);
    }

    public function test_a_refused_priority_or_owner_user_field_opens_the_priority_fold_only(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $rank = $this->followingRedirects()
            ->from(route('apps.edit', $app))
            ->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['priority_rank' => '0']))
            ->getContent();
        $this->assertTrue($this->isOpen($rank, 'seccion-priorizacion'));
        $this->assertFalse($this->isOpen($rank, 'seccion-detalle'));

        $owner = $this->followingRedirects()
            ->from(route('apps.edit', $app))
            ->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['owner_user_id' => '999999']))
            ->getContent();
        $this->assertTrue($this->isOpen($owner, 'seccion-priorizacion'));
        $this->assertFalse($this->isOpen($owner, 'seccion-detalle'));
    }

    public function test_an_error_in_an_open_group_leaves_the_folds_closed(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $html = $this->followingRedirects()
            ->from(route('apps.edit', $app))
            ->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['name' => '']))
            ->getContent();

        $this->assertFalse($this->isOpen($html, 'seccion-detalle'));
        $this->assertFalse($this->isOpen($html, 'seccion-priorizacion'));
    }

    public function test_the_create_form_folds_the_same_sections_and_opens_them_on_errors(): void
    {
        $this->signInAs(UserRole::Admin);

        $html = $this->get(route('apps.create'))->assertOk()->getContent();
        $this->assertFalse($this->isOpen($html, 'seccion-detalle'));
        $this->assertFalse($this->isOpen($html, 'seccion-priorizacion'));
        $this->assertStringContainsString('Sin priorizar', $html);

        $html = $this->followingRedirects()
            ->from(route('apps.create'))
            ->post(route('apps.store'), TrackerSaveTest::payload(['next_step' => str_repeat('a', 5001)]))
            ->getContent();
        $this->assertTrue($this->isOpen($html, 'seccion-detalle'));
        $this->assertFalse($this->isOpen($html, 'seccion-priorizacion'));
    }

    public function test_the_summary_text_is_escaped_and_never_echoes_a_hostile_rank(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $html = $this->followingRedirects()
            ->from(route('apps.edit', $app))
            ->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['priority_rank' => '<script>alert(1)</script>']))
            ->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $summary = substr($html, strpos($html, '<details id="seccion-priorizacion"'), 600);
        $this->assertStringNotContainsString('alert(1)', $summary);
        $this->assertStringContainsString('Sin priorizar', $summary);
        $this->assertTrue($this->isOpen($html, 'seccion-priorizacion'));
    }
}
