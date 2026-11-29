<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('contents')) {
            Schema::create('contents', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->string('name', 150);
                $table->string('description', 2000)->nullable();
                $table->boolean('active')->default(true);
                $table->unsignedInteger('base_width');
                $table->unsignedInteger('base_height');
                $table->unsignedInteger('allowed_width_min');
                $table->unsignedInteger('allowed_width_max');
                $table->unsignedInteger('allowed_height_min');
                $table->unsignedInteger('allowed_height_max');
                $table->string('aspect_ratio', 32)->nullable();
                $table->decimal('aspect_ratio_tolerance', 5, 2)->default(0);
                $table->unsignedTinyInteger('rotation')->default(0);
                $table->string('rendering_mode', 16)->default('live');
                $table->unsignedInteger('schedule_interval')->nullable();
                $table->string('language', 16)->default('en');
                $table->string('dithering', 32)->default('ordered');
                $table->json('data_source')->nullable();
                $table->json('layout')->nullable();
                $table->string('last_editor_id', 26)->nullable();
                $table->string('last_editor_name')->nullable();
                $table->timestamp('last_changed_at')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contents');
    }
};
