<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_identifiers', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('created_at');
        });

        Schema::table('contents', function (Blueprint $table): void {
            $table->foreignId('content_id')->nullable()->unique()->constrained('content_identifiers')->restrictOnDelete();
        });

        DB::table('contents')->orderBy('id')->chunkById(100, function ($contents): void {
            foreach ($contents as $content) {
                $id = DB::table('content_identifiers')->insertGetId(['created_at' => now()]);
                throw_if($id < 1, RuntimeException::class, 'A valid content identifier could not be allocated.');
                DB::table('contents')->where('id', $content->id)->update(['content_id' => $id]);
            }
        });

        Schema::table('contents', function (Blueprint $table): void {
            $table->unsignedBigInteger('content_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Content identifiers must remain reserved; this migration cannot be rolled back.');
    }
};
