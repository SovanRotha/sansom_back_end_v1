<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserFeedback;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserFeedback>
 */
class UserFeedbackFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'type' => fake()->randomElement(UserFeedback::TYPES),
            'subject' => fake()->sentence(4),
            'message' => fake()->paragraph(),
            'status' => 'open',
        ];
    }

    public function status(string $status): static
    {
        return $this->state(['status' => $status]);
    }
}
