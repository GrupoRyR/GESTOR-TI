<?php

namespace Database\Factories;

use App\Models\OutboundEmail;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutboundEmail>
 */
class OutboundEmailFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => OutboundEmail::KIND_NEW_APP,
            'dedupe_key' => 'app:'.fake()->unique()->numberBetween(1, 1_000_000),
            'recipient' => fake()->unique()->safeEmail(),
            'subject' => 'Nueva aplicación: '.fake()->bothify('APP-##'),
            'body_html' => '<p>'.fake()->sentence().'</p>',
            'headers' => null,
            'status' => OutboundEmail::STATUS_PENDING,
            'attempts' => 0,
            'last_error' => null,
            'available_at' => null,
            'sent_at' => null,
        ];
    }

    public function sending(): static
    {
        return $this->state(['status' => OutboundEmail::STATUS_SENDING, 'attempts' => 1]);
    }

    public function sent(): static
    {
        return $this->state(fn () => [
            'status' => OutboundEmail::STATUS_SENT,
            'attempts' => 1,
            'sent_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state([
            'status' => OutboundEmail::STATUS_FAILED,
            'attempts' => 1,
            'last_error' => 'Graph sendMail request failed with HTTP 403 (ErrorAccessDenied)',
        ]);
    }
}
