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
        Schema::create('base_render_problems', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('content_id')->nullable()->constrained()->nullOnDelete();
            $table->string('content_name');
            $table->boolean('critical');
            $table->unsignedInteger('attempts');
            $table->text('message')->nullable();
            $table->longText('exception')->nullable();
            $table->string('job_id')->nullable();
            $table->json('context')->nullable();
            $table->string('stage', 16)->default('base');
            $table->string('variant_key', 64)->nullable()->index();
            $table->json('recipients');
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('base_render_problems');
    }
};
