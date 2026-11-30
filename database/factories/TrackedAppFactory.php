<?php

namespace Database\Factories;

use App\Enums\AppOrigin;
use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Models\TrackedApp;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TrackedApp>
 */
class TrackedAppFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $origin = fake()->randomElement(AppOrigin::cases());

        return [
            'code' => ($origin === AppOrigin::Ti ? 'APP-' : 'CLD-').fake()->unique()->numberBetween(100, 999999),
            'name' => fake()->words(3, true),
            'company_scope' => fake()->randomElement(CompanyScope::cases()),
            'origin' => $origin,
            'status' => fake()->randomElement(AppStatus::cases()),
            'progress' => fake()->numberBetween(0, 100),
            'owner_name' => fake()->name(),
            'target_date' => fake()->dateTimeBetween('+1 month', '+1 year')->format('Y-m-d'),
            'areas' => fake()->randomElements(['Ventas', 'Cartera', 'TI', 'RH', 'HSE', 'Compras'], 2),
            'description' => fake()->sentence(),
            'priority_rank' => null,
            'priority_tier' => null,
            'possible_duplicate' => false,
        ];
    }

    public function prioritized(int $rank, PriorityTier $tier = PriorityTier::Mediano): static
    {
        return $this->state(fn () => ['priority_rank' => $rank, 'priority_tier' => $tier]);
    }
}
