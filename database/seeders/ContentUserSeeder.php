<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class ContentUserSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();

        foreach (ContentSeeder::fixtures() as $content) {
            $assignment = ['content_id' => $content['id'], 'user_id' => $admin->id];
            if (! DB::table('content_user')->where($assignment)->exists()) {
                DB::table('content_user')->insert([...$assignment, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
