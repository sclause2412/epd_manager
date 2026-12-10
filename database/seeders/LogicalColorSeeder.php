<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Support\LogicalColors;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LogicalColorSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Arr::only(LogicalColors::REFERENCE_HEX, ['black', 'white', 'red']) as $name => $hex) {
            if (! DB::table('logical_colors')->where('name', $name)->exists()) {
                DB::table('logical_colors')->insert([
                    'id' => (string) Str::ulid(),
                    'name' => $name,
                    'reference_hex' => $hex,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
}
