<?php

namespace Database\Factories;

use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectRoleMember>
 */
class ProjectRoleMemberFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $n = fake()->unique()->numberBetween(1, 999999);

        return [
            'project_role_id' => ProjectRole::factory(),
            'name' => 'Persona '.$n,
            'email' => 'persona'.$n.'@example.test',
        ];
    }
}
