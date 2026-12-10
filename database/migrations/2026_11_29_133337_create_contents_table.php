<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contents', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('content_id')->unique()->constrained('content_identifiers')->restrictOnDelete();
            $table->string('name', 150);
            $table->string('description', 2000)->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('activation_generation')->default(0);
            $table->unsignedInteger('base_width');
            $table->unsignedInteger('base_height');
            $table->unsignedSmallInteger('rotation')->default(0);
            $table->string('rendering_mode', 16)->default('live');
            $table->unsignedInteger('schedule_interval')->nullable();
            $table->string('language', 16)->default('en');
            $table->json('data_source')->nullable();
            $table->json('layout')->nullable();
            $table->string('creator_id', 26)->nullable();
            $table->string('creator_name')->nullable();
            $table->string('last_editor_id', 26)->nullable();
            $table->string('last_editor_name')->nullable();
            $table->timestamp('last_changed_at')->nullable();
            $table->string('finished_render_path')->nullable();
            $table->string('finished_render_hash', 64)->nullable();
            $table->string('finished_render_input_hash', 64)->nullable();
            $table->timestamp('finished_rendered_at')->nullable();
            $table->timestamp('finished_render_checked_at')->nullable();
            $table->string('finished_render_status')->nullable();
            $table->uuid('finished_render_request_id')->nullable();
            $table->json('finished_render_warnings')->nullable();
            $table->json('finished_render_snapshot')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contents');
    }
};
