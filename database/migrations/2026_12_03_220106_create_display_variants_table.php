<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('display_variants', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->foreignUlid('content_id')->constrained()->cascadeOnDelete();
            $table->string('response_id', 64)->index();
            $table->string('body_hash', 64);
            $table->string('path');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->unsignedTinyInteger('version')->default(1);
            $table->unsignedInteger('size');
            $table->timestamp('last_accessed_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('display_variants');
    }
};
