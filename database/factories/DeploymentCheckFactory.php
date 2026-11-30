<?php

namespace Database\Factories;

use App\Models\Deployment;
use App\Models\DeploymentCheck;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeploymentCheck>
 */
class DeploymentCheckFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'deployment_id' => Deployment::factory(),
            'project_role_id' => null,
            'role_key' => 'rol-de-prueba',
            'position' => fake()->unique()->numberBetween(1, 60000),
            'text' => 'Abrir la pantalla y revisar el total.',
            'status' => DeploymentCheck::STATUS_PENDING,
        ];
    }
}
