<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ContentLogicalColorSeeder extends Seeder
{
    public function run(): void
    {
        $colors = DB::table('logical_colors')->whereIn('name', ['black', 'red'])->pluck('id', 'name');
        throw_unless($colors->has('black') && $colors->has('red'), RuntimeException::class, 'Seed black and red logical colors first.');

        foreach (ContentSeeder::fixtures() as $content) {
            if (DB::table('content_logical_color')->where('content_id', $content['id'])->exists()) {
                continue;
            }

            DB::table('content_logical_color')->insert([
                ['content_id' => $content['id'], 'logical_color_id' => $colors['black']],
                ['content_id' => $content['id'], 'logical_color_id' => $colors['red']],
            ]);
        }
    }
}
