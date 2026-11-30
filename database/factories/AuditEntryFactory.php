<?php

namespace Database\Factories;

use App\Models\AuditEntry;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditEntry>
 */
class AuditEntryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'auditable_type' => (new TrackedApp)->getMorphClass(),
            'auditable_id' => TrackedApp::factory(),
            // The app the entry belongs to: the auditable itself unless a test says otherwise.
            'app_id' => fn (array $attributes) => $attributes['auditable_id'],
            'user_id' => User::factory(),
            'event' => fake()->randomElement(['created', 'updated', 'deleted']),
            'channel' => 'web',
            'old_values' => null,
            'new_values' => ['status' => 'pendiente'],
        ];
    }
}
