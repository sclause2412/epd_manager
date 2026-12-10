<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('display_api_keys', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->text('description')->nullable();
            $table->text('encrypted_key');
            $table->char('key_hash', 64)->unique();
            $table->boolean('active')->default(true);
            $table->timestamp('last_successful_use_at')->nullable();
            $table->timestamp('last_failed_use_at')->nullable();
            $table->foreignUlid('replacement_key_id')->nullable()->unique()
                ->constrained('display_api_keys')->nullOnDelete();
            $table->timestamp('rotation_expires_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('display_api_keys');
    }
};
