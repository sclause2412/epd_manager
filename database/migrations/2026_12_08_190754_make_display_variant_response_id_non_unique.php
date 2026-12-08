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
        Schema::table('display_variants', function (Blueprint $table): void {
            $table->dropUnique(['response_id']);
            $table->index('response_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('display_variants', function (Blueprint $table): void {
            $table->dropIndex(['response_id']);
            $table->unique('response_id');
        });
    }
};
