<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Identity;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Identity>
 */
class IdentityFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'company_id' => Company::factory(),
            'tenant_id' => fake()->uuid(),
            'object_id' => fake()->uuid(),
            'email' => fake()->unique()->safeEmail(),
        ];
    }
}
