<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('contents', function (Blueprint $table) {
            $table->string('base_render_path')->nullable();
            $table->string('base_render_hash', 64)->nullable();
            $table->string('base_render_input_hash', 64)->nullable();
            $table->timestamp('base_rendered_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contents', function (Blueprint $table) {
            $table->dropColumn(['base_render_path', 'base_render_hash', 'base_render_input_hash', 'base_rendered_at']);
        });
    }
};
