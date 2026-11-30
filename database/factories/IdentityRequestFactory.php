<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\IdentityRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<IdentityRequest>
 */
class IdentityRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => fake()->uuid(),
            'object_id' => fake()->uuid(),
            'email' => fake()->unique()->safeEmail(),
            'name' => fake()->name(),
            'company_id' => Company::factory(),
            'last_seen_at' => now(),
        ];
    }
}
