<?php

namespace Database\Factories;

use App\Models\Comment;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Comment>
 */
class CommentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'app_id' => TrackedApp::factory(),
            'user_id' => User::factory(),
            'kind' => Comment::KIND_COMMENT,
            'body' => fake()->paragraph(),
            'source_message_id' => null,
        ];
    }

    public function fromEmail(): static
    {
        return $this->state(fn () => [
            'user_id' => null,
            'kind' => Comment::KIND_EMAIL,
            'source_message_id' => '<'.fake()->uuid().'@mail.example.test>',
        ]);
    }
}
