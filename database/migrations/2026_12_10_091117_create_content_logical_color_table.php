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
        Schema::create('content_logical_color', function (Blueprint $table): void {
            $table->foreignUlid('content_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('logical_color_id')->constrained()->restrictOnDelete();
            $table->primary(['content_id', 'logical_color_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('content_logical_color');
    }
};
