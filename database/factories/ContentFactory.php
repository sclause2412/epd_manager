<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Content;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Content>
 */
final class ContentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(3, true),
            'description' => fake()->optional()->sentence(),
            'active' => true,
            'base_width' => 800,
            'base_height' => 480,
            'rotation' => 0,
            'rendering_mode' => 'live',
            'language' => 'en',
        ];
    }
}
