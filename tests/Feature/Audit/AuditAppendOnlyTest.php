<?php

namespace Tests\Feature\Audit;

use App\Models\AuditEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AuditAppendOnlyTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_entry_can_be_created(): void
    {
        $entry = AuditEntry::factory()->create(['new_values' => ['name' => 'X']]);

        $this->assertModelExists($entry);
    }

    public function test_updating_an_entry_throws_and_leaves_the_row_unchanged(): void
    {
        $entry = AuditEntry::factory()->create(['event' => 'created', 'new_values' => ['name' => 'Original']]);

        try {
            $entry->update(['new_values' => ['name' => 'Tampered']]);
            $this->fail('An audit entry must not be updatable.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->assertSame(['name' => 'Original'], $entry->fresh()->new_values);
    }

    public function test_saving_a_changed_existing_entry_throws(): void
    {
        $entry = AuditEntry::factory()->create();
        $entry->event = 'deleted';

        $this->expectException(LogicException::class);
        $entry->save();
    }

    public function test_deleting_an_entry_throws_and_the_row_stays(): void
    {
        $entry = AuditEntry::factory()->create();

        try {
            $entry->delete();
            $this->fail('An audit entry must not be deletable.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->assertModelExists($entry);
    }

    public function test_force_deleting_and_destroying_throw_too(): void
    {
        $entry = AuditEntry::factory()->create();

        try {
            $entry->forceDelete();
            $this->fail('forceDelete must be refused.');
        } catch (LogicException) {
        }
        try {
            AuditEntry::destroy($entry->id);
            $this->fail('destroy must be refused.');
        } catch (LogicException) {
        }

        $this->assertModelExists($entry);
    }
}
