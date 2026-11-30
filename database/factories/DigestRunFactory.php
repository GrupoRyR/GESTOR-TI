<?php

namespace Database\Factories;

use App\Models\DigestRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DigestRun>
 */
class DigestRunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'from_audit_id' => 1,
            'to_audit_id' => 1,
            'entries_count' => 1,
            'recipients_count' => 1,
        ];
    }
}
