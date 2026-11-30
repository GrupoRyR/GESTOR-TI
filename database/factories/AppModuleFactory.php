<?php

namespace Database\Factories;

use App\Models\AppModule;
use App\Models\TrackedApp;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AppModule>
 */
class AppModuleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // The name key is filled by the observer on save.
        return [
            'app_id' => TrackedApp::factory(),
            'name' => fake()->unique()->words(2, true),
        ];
    }
}
