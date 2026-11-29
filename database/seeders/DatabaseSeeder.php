<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

final class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        User::query()->updateOrCreate([
            'email' => 'admin@example.com',
        ], [
            'name' => 'Administrator',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'permission_admin' => true,
            'permission_create' => false,
            'permission_edit' => false,
            'permission_delete' => false,
            'permission_setup' => false,
        ]);

        User::query()->updateOrCreate([
            'email' => 'user@example.com',
        ], [
            'name' => 'Normal User',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'permission_admin' => false,
            'permission_create' => true,
            'permission_edit' => true,
            'permission_delete' => true,
            'permission_setup' => false,
        ]);

        User::query()->updateOrCreate([
            'email' => 'setup@example.com',
        ], [
            'name' => 'Setup User',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'permission_admin' => false,
            'permission_create' => false,
            'permission_edit' => false,
            'permission_delete' => false,
            'permission_setup' => true,
        ]);

        User::query()->updateOrCreate([
            'email' => 'guest@example.com',
        ], [
            'name' => 'Guest User',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'permission_admin' => false,
            'permission_create' => false,
            'permission_edit' => false,
            'permission_delete' => false,
            'permission_setup' => false,
        ]);

    }
}
