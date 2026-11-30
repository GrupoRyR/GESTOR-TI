<?php

namespace Tests\Feature\People;

use App\Models\Person;
use App\Models\TrackedApp;
use Database\Seeders\TrackedAppSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The catalog of people at the data level: the table, the comparison key, the migration that seeds it (the two
 * starting names plus the owners already stored) and that going back or running it again is harmless.
 */
class PeopleCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_11_000001_create_people_table.php');
    }

    /** An app with the given owner text, created without events (no audit, no mail). */
    private function appOwnedBy(string $code, ?string $owner): TrackedApp
    {
        $app = TrackedApp::withoutEvents(fn () => TrackedApp::factory()->create(['code' => $code]));
        DB::table('apps')->where('id', $app->id)->update(['owner_name' => $owner]);

        return $app;
    }

    /** @return list<string> */
    private function names(): array
    {
        return DB::table('people')->orderBy('id')->pluck('name')->all();
    }

    public function test_the_table_has_the_expected_columns_and_starts_with_the_two_people(): void
    {
        $this->assertTrue(Schema::hasColumns('people', ['id', 'name', 'name_key', 'created_at', 'updated_at']));
        $this->assertSame(['Jorge Cano', 'Luis Henao'], $this->names());
    }

    public function test_the_key_is_the_lower_case_name_and_follows_a_rename(): void
    {
        $person = Person::query()->create(['name' => 'María Pérez']);
        $this->assertSame('maría pérez', $person->name_key);

        $person->name = 'ÁNGELA Ruiz';
        $person->save();
        $this->assertSame('ángela ruiz', $person->fresh()->name_key);
    }

    public function test_the_key_is_set_even_when_model_events_are_off(): void
    {
        $person = Person::withoutEvents(fn () => Person::query()->create(['name' => 'Sin Eventos']));

        $this->assertSame('sin eventos', $person->name_key);
    }

    public function test_the_key_cannot_be_mass_assigned(): void
    {
        $person = Person::query()->create(['name' => 'Ana Lopez', 'name_key' => 'otro']);

        $this->assertSame('ana lopez', $person->name_key);
    }

    public function test_the_same_name_in_another_case_is_refused_by_the_database(): void
    {
        $this->expectException(QueryException::class);

        Person::query()->create(['name' => 'JORGE CANO']);
    }

    public function test_canonical_finds_the_catalog_spelling_in_any_case(): void
    {
        $this->assertSame('Jorge Cano', Person::canonical('jorge cano'));
        $this->assertSame('Luis Henao', Person::canonical('LUIS HENAO'));
        $this->assertNull(Person::canonical('Nadie Aqui'));
    }

    public function test_ensure_adds_a_missing_name_once_and_returns_the_catalog_spelling(): void
    {
        $this->assertSame('Ana Lopez', Person::ensure("  Ana \t Lopez "));
        $this->assertSame('Ana Lopez', Person::ensure('ana lopez'));
        $this->assertSame(1, Person::query()->where('name_key', 'ana lopez')->count());
    }

    public function test_names_are_alphabetical_for_the_dropdown(): void
    {
        Person::query()->create(['name' => 'Ana Lopez']);
        Person::query()->create(['name' => 'zoe Diaz']);

        $this->assertSame(['Ana Lopez', 'Jorge Cano', 'Luis Henao', 'zoe Diaz'], Person::names());
    }

    // --- the migration --------------------------------------------------------------------------

    public function test_the_migration_seeds_the_two_names_and_every_distinct_owner_already_stored(): void
    {
        $this->appOwnedBy('APP-01', 'Miguel Angel Martinez');
        $this->appOwnedBy('APP-02', '  Miguel   Angel Martinez ');
        $this->appOwnedBy('APP-03', 'miguel angel martinez');
        $this->appOwnedBy('APP-04', 'Equipo Cartera');
        $this->appOwnedBy('APP-05', 'jorge cano');
        $this->appOwnedBy('APP-06', '');
        $this->appOwnedBy('APP-07', '   ');
        $this->appOwnedBy('APP-08', null);
        Schema::drop('people');

        $this->migration()->up();

        $this->assertSame(['Jorge Cano', 'Luis Henao', 'Miguel Angel Martinez', 'Equipo Cartera'], $this->names());
    }

    public function test_the_migration_does_not_change_the_apps(): void
    {
        $this->appOwnedBy('APP-01', '  Miguel   Angel Martinez ');
        $this->appOwnedBy('APP-02', 'miguel angel martinez');
        $before = DB::table('apps')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        Schema::drop('people');

        $this->migration()->up();

        $this->assertSame($before, DB::table('apps')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
    }

    public function test_the_migration_skips_a_name_longer_than_the_limit(): void
    {
        $this->appOwnedBy('APP-01', str_repeat('a', 151));
        Schema::drop('people');

        $this->migration()->up();

        $this->assertSame(['Jorge Cano', 'Luis Henao'], $this->names());
    }

    public function test_running_the_migration_again_adds_nothing(): void
    {
        $this->appOwnedBy('APP-01', 'Miguel Angel Martinez');
        Schema::drop('people');
        $this->migration()->up();
        $first = $this->names();

        $this->migration()->up();

        $this->assertSame($first, $this->names());
    }

    public function test_running_the_migration_again_keeps_a_person_added_in_the_meantime(): void
    {
        Person::query()->create(['name' => 'Ana Lopez']);

        $this->migration()->up();

        $this->assertSame(['Jorge Cano', 'Luis Henao', 'Ana Lopez'], $this->names());
    }

    public function test_going_back_drops_the_table_and_leaves_the_owners_of_the_apps(): void
    {
        $app = $this->appOwnedBy('APP-01', 'Miguel Angel Martinez');

        $this->migration()->down();

        $this->assertFalse(Schema::hasTable('people'));
        $this->assertSame('Miguel Angel Martinez', DB::table('apps')->where('id', $app->id)->value('owner_name'));
    }

    // --- the seeder -----------------------------------------------------------------------------

    public function test_the_inventory_seeder_adds_the_owner_it_loads_to_the_catalog(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $this->assertNotNull(Person::canonical('Miguel Angel Martinez'));
        // The starting names are still there once.
        $this->assertSame(1, Person::query()->where('name_key', 'jorge cano')->count());
    }
}
