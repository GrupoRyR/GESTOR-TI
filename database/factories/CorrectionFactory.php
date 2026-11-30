<?php

namespace Database\Factories;

use App\Models\Correction;
use App\Models\TrackedApp;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Correction>
 */
class CorrectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'app_id' => TrackedApp::factory(),
            'description' => fake()->sentence(),
            'status' => Correction::STATUS_PENDING,
            'created_by_user_id' => null,
            'completed_by_user_id' => null,
            'completed_at' => null,
        ];
    }

    /** A correction with a picture. Only the columns: no file is written, so tests that serve it create the file too. */
    public function withImage(): static
    {
        return $this->state(fn (array $attributes) => [
            'image_path' => 'corrections/1/'.bin2hex(random_bytes(20)).'.png',
            'image_mime' => 'image/png',
        ]);
    }

    public function done(): static
    {
        return $this->state(fn () => [
            'status' => Correction::STATUS_DONE,
            'completed_at' => now(),
        ]);
    }
}
