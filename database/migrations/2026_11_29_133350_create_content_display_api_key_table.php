<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('content_display_api_key')) {
            Schema::create('content_display_api_key', function (Blueprint $table) {
                $table->foreignUlid('content_id')->constrained('contents')->cascadeOnDelete();
                $table->foreignUlid('display_api_key_id')->constrained('display_api_keys')->cascadeOnDelete();
                $table->primary(['content_id', 'display_api_key_id'], 'content_api_key_primary');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('content_display_api_key');
    }
};
