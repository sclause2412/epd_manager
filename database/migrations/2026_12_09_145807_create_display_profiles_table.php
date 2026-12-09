<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('display_profiles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->json('colors');
            $table->string('identity', 64)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('display_profiles');
    }
};
