<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\LogicalColor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LogicalColor>
 */
final class LogicalColorFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->word(),
            'reference_hex' => strtoupper(fake()->hexColor()),
        ];
    }
}
