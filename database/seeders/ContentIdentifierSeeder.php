<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class ContentIdentifierSeeder extends Seeder
{
    public function run(): void
    {
        foreach (ContentSeeder::fixtures() as $content) {
            if (! DB::table('content_identifiers')->where('id', $content['content_id'])->exists()) {
                DB::table('content_identifiers')->insert([
                    'id' => $content['content_id'],
                    'created_at' => now(),
                ]);
            }
        }
    }
}
