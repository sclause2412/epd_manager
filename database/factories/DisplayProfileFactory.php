<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DisplayProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DisplayProfile>
 */
final class DisplayProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'width' => 800,
            'height' => 480,
            'colors' => ['white', 'black', 'red'],
        ];
    }
}
