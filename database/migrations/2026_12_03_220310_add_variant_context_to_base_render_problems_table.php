<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('base_render_problems', function (Blueprint $table): void {
            $table->string('stage', 16)->default('base');
            $table->string('variant_key', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('base_render_problems', function (Blueprint $table): void {
            $table->dropIndex(['variant_key']);
            $table->dropColumn(['stage', 'variant_key']);
        });
    }
};
