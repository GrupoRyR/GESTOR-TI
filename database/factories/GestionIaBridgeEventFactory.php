<?php

namespace Database\Factories;

use App\Models\GestionIaBridgeEvent;
use App\Support\GestionIa\BridgeEvents;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invented bridge change events (contract 1.5): a type and a time, as BridgeEvents writes them.
 *
 * @extends Factory<GestionIaBridgeEvent>
 */
class GestionIaBridgeEventFactory extends Factory
{
    protected $model = GestionIaBridgeEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => fake()->randomElement(BridgeEvents::TYPES),
            'created_at' => now(),
        ];
    }

    public function type(string $type): static
    {
        return $this->state(fn () => ['type' => $type]);
    }
}
