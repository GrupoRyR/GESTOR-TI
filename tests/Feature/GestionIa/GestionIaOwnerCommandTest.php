<?php

namespace Tests\Feature\GestionIa;

use App\Models\AuditEntry;
use App\Models\Setting;
use App\Models\User;
use App\Support\GestionIa\Owner;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * G4b `php artisan gestion-ia:owner {email} {--clear}`: marks exactly one Admin account as the owner of «Mis pendientes».
 * It refuses an unknown e-mail and a non-Admin, a second owner replaces the first, and every change is audited from the
 * console. Invented accounts only.
 */
class GestionIaOwnerCommandTest extends TestCase
{
    use RefreshDatabase;

    private function ownerEntries()
    {
        return AuditEntry::query()->where('event', 'setting_changed')->orderBy('id')->get()
            ->filter(fn (AuditEntry $entry) => ($entry->new_values['key'] ?? null) === Settings::GESTION_IA_OWNER)->values();
    }

    public function test_it_sets_an_admin_as_the_owner_and_audits_it(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'duena@example.test']);

        $this->assertSame(0, Artisan::call('gestion-ia:owner', ['email' => 'duena@example.test']));
        $output = trim(Artisan::output());

        $this->assertSame($admin->id, Owner::id());
        $this->assertStringContainsString("user {$admin->id}", $output);
        $this->assertCount(1, preg_split('/\R/', $output), 'The command prints only its result line.');

        $entry = $this->ownerEntries()->sole();
        $this->assertSame('console', $entry->channel);
        $this->assertSame((string) $admin->id, $entry->new_values['value']);
        $this->assertNull($entry->old_values['value']);
    }

    public function test_the_e_mail_is_matched_without_regard_to_case_or_spaces(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'duena@example.test']);

        $this->assertSame(0, Artisan::call('gestion-ia:owner', ['email' => '  Duena@Example.TEST ']));
        $this->assertSame($admin->id, Owner::id());
    }

    public function test_it_refuses_a_user_who_is_not_an_admin(): void
    {
        foreach (['gerencia', 'owner', 'reader'] as $role) {
            User::factory()->{$role}()->create(['email' => $role.'@example.test']);

            $this->assertSame(1, Artisan::call('gestion-ia:owner', ['email' => $role.'@example.test']));
        }

        $this->assertNull(Owner::id());
        $this->assertSame(0, Setting::query()->count());
        $this->assertCount(0, $this->ownerEntries());
    }

    public function test_it_refuses_an_unknown_e_mail_and_a_missing_one(): void
    {
        $this->assertSame(1, Artisan::call('gestion-ia:owner', ['email' => 'nadie@example.test']));
        $this->assertSame(1, Artisan::call('gestion-ia:owner'));

        $this->assertNull(Owner::id());
        $this->assertCount(0, $this->ownerEntries());
    }

    public function test_a_second_owner_replaces_the_first(): void
    {
        $first = User::factory()->admin()->create(['email' => 'uno@example.test']);
        $second = User::factory()->admin()->create(['email' => 'dos@example.test']);

        $this->assertSame(0, Artisan::call('gestion-ia:owner', ['email' => 'uno@example.test']));
        $this->assertSame(0, Artisan::call('gestion-ia:owner', ['email' => 'dos@example.test']));

        $this->assertSame($second->id, Owner::id());
        $this->assertSame(1, Setting::query()->where('key', Settings::GESTION_IA_OWNER)->count());

        $entries = $this->ownerEntries();
        $this->assertCount(2, $entries);
        $this->assertSame((string) $first->id, $entries[1]->old_values['value']);
        $this->assertSame((string) $second->id, $entries[1]->new_values['value']);
    }

    public function test_clear_removes_the_owner_and_audits_it(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'duena@example.test']);
        Artisan::call('gestion-ia:owner', ['email' => 'duena@example.test']);

        $this->assertSame(0, Artisan::call('gestion-ia:owner', ['--clear' => true]));

        $this->assertNull(Owner::id());
        $this->assertSame(0, Setting::query()->where('key', Settings::GESTION_IA_OWNER)->count());
        $entry = $this->ownerEntries()->last();
        $this->assertSame((string) $admin->id, $entry->old_values['value']);
        $this->assertNull($entry->new_values['value']);
        $this->assertSame('console', $entry->channel);

        // Clearing twice, or an e-mail together with --clear, changes nothing more.
        $this->assertSame(0, Artisan::call('gestion-ia:owner', ['--clear' => true]));
        $this->assertSame(1, Artisan::call('gestion-ia:owner', ['email' => 'duena@example.test', '--clear' => true]));
        $this->assertCount(2, $this->ownerEntries());
    }
}
