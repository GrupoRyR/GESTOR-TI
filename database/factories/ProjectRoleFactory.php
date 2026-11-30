<?php

namespace Database\Factories;

use App\Models\ProjectRole;
use App\Models\TrackedApp;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectRole>
 */
class ProjectRoleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = 'Rol '.fake()->unique()->numberBetween(1, 999999);

        return [
            'app_id' => TrackedApp::factory(),
            'key' => ProjectRole::keyFromName($name),
            'name' => $name,
            'is_approver' => false,
        ];
    }

    public function approver(): static
    {
        return $this->state(fn () => ['is_approver' => true]);
    }
}
