<?php

namespace Database\Factories;

use App\Models\InboundMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboundMessage>
 */
class InboundMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'internet_message_id' => fake()->unique()->uuid().'@mail.example.test',
            'graph_id' => 'AAMkAD'.fake()->unique()->bothify('????####'),
            'received_at' => now(),
            'sender' => fake()->safeEmail(),
            'subject' => 'RE: '.fake()->sentence(3),
            'outcome' => InboundMessage::OUTCOME_IGNORED,
            'reason' => 'no_token',
            'comment_id' => null,
        ];
    }

    public function commented(?int $commentId = null): static
    {
        return $this->state(['outcome' => InboundMessage::OUTCOME_COMMENTED, 'reason' => null, 'comment_id' => $commentId]);
    }
}
