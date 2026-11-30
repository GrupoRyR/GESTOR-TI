<?php

namespace Database\Factories;

use App\Models\GestionIaTask;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented manual to-dos of the hub (G4b). Never a real task: ids, offices and texts are made up.
 *
 * @extends Factory<GestionIaTask>
 */
class GestionIaTaskFactory extends Factory
{
    protected $model = GestionIaTask::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'external_id' => 'tarea-'.fake()->unique()->numerify('######'),
            'office' => fake()->randomElement(['cartera', 'portal', 'bodega']),
            'title' => 'Revisar el informe de prueba',
            'level' => 1,
            'minutes' => 10,
            'unblocks' => 'La entrega de prueba',
            'steps' => ['Abrir el informe de prueba', 'Marcar lo que falta'],
            'why' => 'Es un ejemplo inventado.',
            'status' => GestionIaTask::STATUS_PENDING,
        ];
    }

    public function done(string $by = GestionIaTask::DONE_BY_HUB): static
    {
        return $this->state(fn () => [
            'status' => GestionIaTask::STATUS_DONE,
            'done_by' => $by,
            'done_at' => now(),
        ]);
    }
}
