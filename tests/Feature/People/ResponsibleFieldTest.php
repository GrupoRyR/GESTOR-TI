<?php

namespace Tests\Feature\People;

use App\Enums\UserRole;
use App\Models\Person;
use App\Models\TrackedApp;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tracker\TrackerSaveTest;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The responsible of an app is chosen from the catalog: the dropdown, what the save accepts (the catalog, the
 * stored name, nothing) and what it refuses, and the "Agregar responsable" button of the form.
 */
class ResponsibleFieldTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05', array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge(['code' => $code, 'name' => 'Panel'], $attributes));
    }

    /** The options of the select "Responsable" as [value => selected?]. */
    private function selectOptions(string $html): array
    {
        preg_match('/<select id="campo-owner_name".*?<\/select>/s', $html, $select);
        $this->assertNotEmpty($select, 'the responsible select is missing');
        preg_match_all('/<option value="([^"]*)"([^>]*)>/', $select[0], $matches, PREG_SET_ORDER);

        $options = [];
        foreach ($matches as $match) {
            $options[html_entity_decode($match[1])] = str_contains($match[2], 'selected');
        }

        return $options;
    }

    // --- the dropdown ---------------------------------------------------------------------------

    public function test_the_create_form_offers_no_responsible_and_the_catalog(): void
    {
        $this->signInAs(UserRole::Admin);
        Person::query()->create(['name' => 'Ana Lopez']);

        $html = $this->get(route('apps.create'))->assertOk()->getContent();

        $this->assertSame(['' => true, 'Ana Lopez' => false, 'Jorge Cano' => false, 'Luis Henao' => false], $this->selectOptions($html));
        $this->assertStringContainsString('Sin responsable', $html);
        $this->assertStringNotContainsString('name="owner_name" type="text"', $html);
    }

    public function test_the_edit_form_selects_the_stored_responsible(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp(attributes: ['owner_name' => 'Luis Henao']);

        $options = $this->selectOptions($this->get(route('apps.edit', $app))->assertOk()->getContent());

        $this->assertSame(['' => false, 'Jorge Cano' => false, 'Luis Henao' => true], $options);
    }

    public function test_a_stored_name_outside_the_catalog_stays_selectable_and_marked(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp(attributes: ['owner_name' => 'Equipo Cartera']);

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();

        $this->assertSame(['' => false, 'Equipo Cartera' => true, 'Jorge Cano' => false, 'Luis Henao' => false], $this->selectOptions($html));
        $this->assertStringContainsString('Equipo Cartera (actual, fuera de la lista)', $html);
    }

    public function test_a_stored_name_that_matches_the_catalog_in_another_case_is_not_listed_twice(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp(attributes: ['owner_name' => 'jorge cano']);

        $options = $this->selectOptions($this->get(route('apps.edit', $app))->assertOk()->getContent());

        $this->assertSame(['' => false, 'Jorge Cano' => false, 'Luis Henao' => false], $options);
    }

    public function test_names_are_escaped_in_the_options(): void
    {
        $this->signInAs(UserRole::Admin);
        $evil = '<script>alert(1)</script>';
        Person::query()->create(['name' => $evil]);
        $app = $this->makeApp(attributes: ['owner_name' => $evil]);

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();

        $this->assertStringNotContainsString($evil, $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_the_add_control_posts_the_form_to_the_catalog_route(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $edit = $this->get(route('apps.edit', $app))->assertOk()->getContent();
        $create = $this->get(route('apps.create'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<input id="campo-new_person" name="new_person" type="text"[^>]*maxlength="150"/', $edit);
        $button = '/<button type="submit" formaction="'.preg_quote(route('people.store'), '/').'" formnovalidate name="return_to" value="%s" class="g-btn">Agregar responsable<\/button>/';
        $this->assertMatchesRegularExpression(sprintf($button, 'APP-05'), $edit);
        $this->assertMatchesRegularExpression(sprintf($button, 'nuevo'), $create);
    }

    public function test_enter_in_a_field_saves_the_form_because_the_first_submit_button_is_the_save_one(): void
    {
        $this->signInAs(UserRole::Admin);

        $html = $this->get(route('apps.create'))->assertOk()->getContent();

        // The first submit button after the start of the app form (the header has its own form, for signing out).
        $form = substr($html, strpos($html, '<form method="POST" action="'.route('apps.store').'"'));
        preg_match('/<button type="submit"[^>]*>[^<]*<\/button>/', $form, $first);

        $this->assertSame('<button type="submit" class="sr-only" tabindex="-1" aria-hidden="true">Crear aplicación</button>', $first[0]);
        $this->assertLessThan(strpos($form, 'formaction='), strpos($form, $first[0]));
    }

    public function test_a_reader_cannot_open_the_form(): void
    {
        $this->signInAs(UserRole::Reader);

        $this->get(route('apps.create'))->assertForbidden();
    }

    // --- saving ---------------------------------------------------------------------------------

    public function test_create_accepts_a_catalog_name_and_stores_the_catalog_spelling(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('apps.store'), TrackerSaveTest::payload(['owner_name' => 'jorge cano']))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Jorge Cano', TrackedApp::query()->where('code', 'APP-90')->sole()->owner_name);
    }

    public function test_create_accepts_no_responsible(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('apps.store'), TrackerSaveTest::payload(['owner_name' => '']))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNull(TrackedApp::query()->where('code', 'APP-90')->sole()->owner_name);
    }

    public function test_create_refuses_a_name_that_is_not_in_the_catalog(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->from(route('apps.create'))
            ->post(route('apps.store'), TrackerSaveTest::payload(['owner_name' => 'Nadie Aqui']))
            ->assertRedirect(route('apps.create'))
            ->assertSessionHasErrors(['owner_name' => 'Elige un responsable de la lista o agrégalo con «Agregar responsable».']);

        $this->assertSame(0, TrackedApp::query()->count());
    }

    public function test_update_keeps_a_stored_name_that_is_not_in_the_catalog(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp(attributes: ['owner_name' => 'Equipo Cartera']);

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['name' => 'Panel nuevo']))
            ->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $app->fresh();
        $this->assertSame('Panel nuevo', $fresh->name);
        $this->assertSame('Equipo Cartera', $fresh->owner_name);
    }

    public function test_update_refuses_another_name_that_is_not_in_the_catalog(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp(attributes: ['owner_name' => 'Equipo Cartera']);

        $this->from(route('apps.edit', $app))
            ->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['owner_name' => 'Equipo Compras']))
            ->assertRedirect(route('apps.edit', $app))
            ->assertSessionHasErrors('owner_name');

        $this->assertSame('Equipo Cartera', $app->fresh()->owner_name);
    }

    public function test_update_changes_the_responsible_to_a_catalog_person_and_clears_it(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp(attributes: ['owner_name' => 'Equipo Cartera']);

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['owner_name' => 'Luis Henao']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Luis Henao', $app->fresh()->owner_name);

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['owner_name' => '']))
            ->assertSessionHasNoErrors();
        $this->assertNull($app->fresh()->owner_name);
    }

    public function test_an_array_instead_of_a_name_is_refused(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('apps.store'), TrackerSaveTest::payload(['owner_name' => ['Jorge Cano']]))
            ->assertSessionHasErrors('owner_name');
    }

    // --- Agregar responsable --------------------------------------------------------------------

    public function test_adding_a_person_from_the_create_form_keeps_what_was_typed_and_chooses_the_person(): void
    {
        $this->signInAs(UserRole::Admin);
        $typed = TrackerSaveTest::payload(['name' => 'Lo que escribí', 'owner_name' => 'Jorge Cano', 'description' => "Línea 1\nLínea 2"]);

        $this->post(route('people.store'), $typed + ['new_person' => '  Ana   Lopez ', 'return_to' => 'nuevo'])
            ->assertRedirect(route('apps.create').'#campo-owner_name')
            ->assertSessionHas('status')
            ->assertSessionHasInput('name', 'Lo que escribí')
            ->assertSessionHasInput('owner_name', 'Ana Lopez')
            ->assertSessionHasInput('description', "Línea 1\nLínea 2");

        $this->assertSame('Ana Lopez', Person::query()->where('name_key', 'ana lopez')->sole()->name);
        $this->assertSame(0, TrackedApp::query()->count(), 'the app is not saved');
    }

    public function test_the_form_that_comes_back_shows_the_typed_values_and_the_new_person_selected(): void
    {
        $this->signInAs(UserRole::Admin);
        $typed = TrackerSaveTest::payload(['name' => 'Lo que escribí', 'description' => 'Texto largo']);

        $html = $this->post(route('people.store'), $typed + ['new_person' => 'Ana Lopez', 'return_to' => 'nuevo'])
            ->assertRedirect()->getTargetUrl();
        $page = $this->get($html)->assertOk()->getContent();

        $this->assertSame(['' => false, 'Ana Lopez' => true, 'Jorge Cano' => false, 'Luis Henao' => false], $this->selectOptions($page));
        $this->assertStringContainsString('value="Lo que escribí"', $page);
        $this->assertStringContainsString('Responsable agregado y elegido', $page);
    }

    public function test_adding_a_person_from_the_edit_form_goes_back_to_that_form_with_the_version_it_had(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        $typed = TrackerSaveTest::updatePayload($app, ['name' => 'Cambio sin guardar']);

        // The edit form carries _method=PUT, so the route answers to both methods.
        $this->post(route('people.store'), $typed + ['_method' => 'PUT', 'new_person' => 'Ana Lopez', 'return_to' => 'APP-05'])
            ->assertRedirect(route('apps.edit', $app).'#campo-owner_name')
            ->assertSessionHasInput('name', 'Cambio sin guardar')
            ->assertSessionHasInput('version', $typed['version'])
            ->assertSessionHasInput('owner_name', 'Ana Lopez');

        $this->assertNotNull(Person::canonical('Ana Lopez'));
        $this->assertNotSame('Cambio sin guardar', $app->fresh()->name);
    }

    public function test_the_helper_fields_do_not_come_back_in_the_form(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('people.store'), TrackerSaveTest::payload() + ['new_person' => 'Ana Lopez', 'return_to' => 'nuevo'])
            ->assertSessionMissing('_old_input.new_person')
            ->assertSessionMissing('_old_input.return_to')
            ->assertSessionMissing('_old_input._token');
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badNames(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'only spaces' => ["  \n\t "],
            'an array' => [['uno', 'dos']],
            'too long' => [str_repeat('a', Person::MAX_NAME + 1)],
            'not utf-8' => ["Ana\xB1\xFF"],
            'control character' => ["Ana\x07Lopez"],
            'escape character' => ["Ana\x1BLopez"],
        ];
    }

    #[DataProvider('badNames')]
    public function test_a_bad_name_is_refused_keeps_the_form_and_adds_nobody(mixed $name): void
    {
        $this->signInAs(UserRole::Admin);
        $body = TrackerSaveTest::payload(['name' => 'Lo que escribí']) + ['return_to' => 'nuevo'];
        if ($name !== null) {
            $body['new_person'] = $name;
        }

        $this->post(route('people.store'), $body)
            ->assertRedirect(route('apps.create').'#campo-new_person')
            ->assertSessionHasErrors('new_person')
            ->assertSessionHasInput('name', 'Lo que escribí');

        $this->assertSame(2, Person::query()->count());
    }

    public function test_a_name_of_exactly_the_limit_is_accepted(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('people.store'), TrackerSaveTest::payload() + ['new_person' => str_repeat('á', Person::MAX_NAME), 'return_to' => 'nuevo'])
            ->assertSessionHasNoErrors();

        $this->assertSame(3, Person::query()->count());
    }

    public function test_a_duplicate_name_is_refused_whatever_the_case(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('people.store'), TrackerSaveTest::payload() + ['new_person' => 'jORGE cANO', 'return_to' => 'nuevo'])
            ->assertRedirect(route('apps.create').'#campo-new_person')
            ->assertSessionHasErrors(['new_person' => 'Ya existe un responsable con ese nombre. Elígelo en la lista.']);

        $this->assertSame(2, Person::query()->count());
    }

    public function test_the_catalog_holds_at_most_the_limit(): void
    {
        $this->signInAs(UserRole::Admin);
        Person::factory()->count(Person::MAX - 2)->create();
        $this->assertSame(Person::MAX, Person::query()->count());

        $this->post(route('people.store'), TrackerSaveTest::payload() + ['new_person' => 'Uno más', 'return_to' => 'nuevo'])
            ->assertRedirect(route('apps.create').'#campo-new_person')
            ->assertSessionHasErrors('new_person');

        $this->assertSame(Person::MAX, Person::query()->count());
    }

    public function test_the_error_of_the_add_control_is_shown_next_to_it(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('people.store'), TrackerSaveTest::payload() + ['new_person' => 'Jorge Cano', 'return_to' => 'nuevo']);
        $page = $this->get(route('apps.create'))->assertOk()->getContent();

        $this->assertStringContainsString('id="campo-new_person-error"', $page);
        $this->assertStringContainsString('Ya existe un responsable con ese nombre.', $page);
        $this->assertStringContainsString('aria-invalid="true"', $page);
    }

    public function test_hostile_text_is_stored_as_text_and_shown_escaped(): void
    {
        $this->signInAs(UserRole::Admin);
        $evil = '<script>alert(1)</script>';

        $this->post(route('people.store'), TrackerSaveTest::payload() + ['new_person' => $evil, 'return_to' => 'nuevo'])
            ->assertSessionHasNoErrors();
        $page = $this->get(route('apps.create'))->assertOk()->getContent();

        $this->assertSame($evil, Person::query()->where('name_key', mb_strtolower($evil))->sole()->name);
        $this->assertStringNotContainsString($evil, $page);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page);
    }

    // --- who may --------------------------------------------------------------------------------

    public function test_admin_and_gerencia_may_add_from_either_form(): void
    {
        foreach ([UserRole::Admin, UserRole::Gerencia] as $i => $role) {
            $this->signInAs($role, 'segurex'.$i);
            $app = $this->makeApp('APP-1'.$i);

            $this->post(route('people.store'), ['new_person' => "Persona $i A", 'return_to' => 'nuevo'])->assertSessionHasNoErrors()->assertRedirect();
            $this->post(route('people.store'), ['new_person' => "Persona $i B", 'return_to' => $app->code])->assertSessionHasNoErrors()->assertRedirect();
        }

        $this->assertSame(6, Person::query()->count());
    }

    public function test_an_owner_may_add_from_the_edit_form_of_their_own_app_only(): void
    {
        $owner = $this->signInAs(UserRole::Owner);
        $own = $this->makeApp('APP-01', ['owner_user_id' => $owner->id]);
        $other = $this->makeApp('APP-02');

        $this->post(route('people.store'), ['new_person' => 'Ana Lopez', 'return_to' => $own->code])->assertRedirect(route('apps.edit', $own).'#campo-owner_name');
        $this->post(route('people.store'), ['new_person' => 'Beto Diaz', 'return_to' => $other->code])->assertForbidden();
        // Owners cannot create apps, so they cannot use the add control of the create form either.
        $this->post(route('people.store'), ['new_person' => 'Carla Ruiz', 'return_to' => 'nuevo'])->assertForbidden();

        $this->assertNotNull(Person::canonical('Ana Lopez'));
        $this->assertNull(Person::canonical('Beto Diaz'));
        $this->assertNull(Person::canonical('Carla Ruiz'));
    }

    public function test_a_reader_may_not_add_anybody(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();

        $this->post(route('people.store'), ['new_person' => 'Ana Lopez', 'return_to' => 'nuevo'])->assertForbidden();
        $this->post(route('people.store'), ['new_person' => 'Ana Lopez', 'return_to' => $app->code])->assertForbidden();

        $this->assertSame(2, Person::query()->count());
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->post(route('people.store'), ['new_person' => 'Ana Lopez', 'return_to' => 'nuevo'])->assertRedirect();

        $this->assertSame(2, Person::query()->count());
    }

    public function test_an_unknown_app_code_is_a_404_for_who_may_add(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('people.store'), ['new_person' => 'Ana Lopez', 'return_to' => 'APP-99'])->assertNotFound();

        $this->assertNull(Person::canonical('Ana Lopez'));
    }

    public function test_the_redirect_never_follows_the_referer(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->from('https://evil.example/')
            ->post(route('people.store'), ['new_person' => 'Jorge Cano', 'return_to' => 'nuevo'])
            ->assertRedirect(route('apps.create').'#campo-new_person');
    }

    // --- routes ---------------------------------------------------------------------------------

    public function test_the_route_is_throttled_like_the_other_app_writes_and_accepts_the_method_override(): void
    {
        $route = Route::getRoutes()->getByName('people.store');

        $this->assertSame('responsables', $route->uri());
        $this->assertContains('POST', $route->methods());
        $this->assertContains('PUT', $route->methods());
        $this->assertContains('throttle:app-writes', $route->gatherMiddleware());
    }

    public function test_the_sixty_first_write_in_a_minute_is_refused(): void
    {
        $this->signInAs(UserRole::Admin);

        foreach (range(1, 60) as $i) {
            $this->post(route('people.store'), ['new_person' => "Persona $i", 'return_to' => 'nuevo'])->assertRedirect();
            if ($i % 40 === 0) {
                Person::query()->where('name', 'like', 'Persona %')->delete();
            }
        }

        $this->post(route('people.store'), ['new_person' => 'Una más', 'return_to' => 'nuevo'])->assertStatus(429);
    }
}
