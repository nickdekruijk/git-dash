<?php

namespace Database\Factories;

use App\Models\ShareToken;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ShareToken>
 */
class ShareTokenFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'token' => Str::random(32),
            'connection' => fake()->slug(2),
            'label' => fake()->name(),
        ];
    }
}
