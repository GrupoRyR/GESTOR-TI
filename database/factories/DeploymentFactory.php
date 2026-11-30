<?php

namespace Database\Factories;

use App\Models\Deployment;
use App\Models\TrackedApp;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Deployment>
 */
class DeploymentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $version = fake()->unique()->regexify('[a-f0-9]{7}');

        return [
            'app_id' => TrackedApp::factory(),
            'external_id' => '20261127-1530-oficina-'.$version,
            'office' => 'oficina',
            'version' => $version,
            'previous_version' => fake()->regexify('[a-f0-9]{7}'),
            'prs' => [fake()->numberBetween(1, 200)],
            'url' => 'https://app.example.test',
            'result' => Deployment::RESULT_OK,
            'summary' => 'Cambio de prueba',
            'qa_before' => ['tests' => 'ok', 'ci' => 'ok', 'security' => 'ok'],
            'qa_after' => ['smoke' => 'ok'],
            'audiences' => [],
            'changes' => 'Texto corto para personas.',
            'technical_report' => 'Pruebas en verde.',
            'payload_hash' => hash('sha256', $version),
            'deployed_at' => now(),
            'status' => Deployment::STATUS_OPEN,
        ];
    }

    public function rolledBack(): static
    {
        return $this->state(fn () => ['result' => Deployment::RESULT_ROLLED_BACK, 'status' => Deployment::STATUS_CLOSED, 'closed_at' => now()]);
    }

    public function closed(): static
    {
        return $this->state(fn () => ['status' => Deployment::STATUS_CLOSED, 'closed_at' => now()]);
    }
}
