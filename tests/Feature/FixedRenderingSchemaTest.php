<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('a content palette rejects duplicate colors', function (): void {
    $contentId = (string) Str::ulid();
    $blackId = (string) Str::ulid();
    $redId = (string) Str::ulid();
    $numericId = DB::table('content_identifiers')->insertGetId(['created_at' => now()]);
    DB::table('contents')->insert([
        'id' => $contentId,
        'content_id' => $numericId,
        'name' => 'Display',
        'base_width' => 800,
        'base_height' => 480,
        'rotation' => 270,
    ]);
    DB::table('logical_colors')->insert([
        ['id' => $blackId, 'name' => 'black', 'reference_hex' => '#000000'],
        ['id' => $redId, 'name' => 'red', 'reference_hex' => '#FF0000'],
    ]);
    DB::table('content_logical_color')->insert([
        ['content_id' => $contentId, 'logical_color_id' => $redId],
        ['content_id' => $contentId, 'logical_color_id' => $blackId],
    ]);

    $this->assertDatabaseHas('content_logical_color', ['content_id' => $contentId, 'logical_color_id' => $blackId]);
    $this->assertDatabaseHas('content_logical_color', ['content_id' => $contentId, 'logical_color_id' => $redId]);
    expect(fn () => DB::table('content_logical_color')->insert([
        'content_id' => $contentId,
        'logical_color_id' => $blackId,
    ]))->toThrow(QueryException::class);
});
