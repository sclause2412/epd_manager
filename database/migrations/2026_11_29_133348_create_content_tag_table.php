<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('content_tag')) {
            Schema::create('content_tag', function (Blueprint $table) {
                $table->foreignUlid('content_id')->constrained('contents')->cascadeOnDelete();
                $table->foreignUlid('tag_id')->constrained('tags')->cascadeOnDelete();
                $table->primary(['content_id', 'tag_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('content_tag');
    }
};
