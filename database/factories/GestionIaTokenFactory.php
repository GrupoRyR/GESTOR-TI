<?php

namespace Database\Factories;

use App\Models\GestionIaToken;
use App\Models\TrackedApp;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Rows only: a test that needs the plain token builds one and stores hashFor() of it.
 *
 * @extends Factory<GestionIaToken>
 */
class GestionIaTokenFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'scope' => GestionIaToken::SCOPE_PROJECT,
            'app_id' => TrackedApp::factory(),
            'name' => 'Coordinador',
            'token_hash' => GestionIaToken::hashFor(GestionIaToken::generate()),
        ];
    }
}
