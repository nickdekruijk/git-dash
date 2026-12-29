<?php

namespace Database\Factories;

use App\Models\GithubConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GithubConnection>
 */
class GithubConnectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->slug(2),
            'label' => fake()->company(),
            'token' => 'ghp_'.fake()->sha1(),
        ];
    }

    public function default(): static
    {
        return $this->state(['is_default' => true]);
    }
}
