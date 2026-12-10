<?php

declare(strict_types=1);

use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;

test('database seeding restores the five test contents and their palettes', function (): void {
    $this->seed(DatabaseSeeder::class);

    $contents = DB::table('contents')->orderBy('content_id')->get();
    expect($contents->pluck('name')->all())->toBe(['Test', 'Test 90°', 'Barcodes', 'QR-Codes', 'All elements'])
        ->and($contents->pluck('content_id')->all())->toBe([1, 2, 3, 4, 5])
        ->and($contents[1]->rotation)->toBe(90);

    foreach ($contents as $content) {
        $colors = DB::table('content_logical_color')
            ->join('logical_colors', 'logical_colors.id', '=', 'content_logical_color.logical_color_id')
            ->where('content_logical_color.content_id', $content->id)
            ->orderBy('logical_colors.name')
            ->pluck('logical_colors.name')
            ->all();
        expect($colors)->toBe(['black', 'red']);
    }

    $barcodes = json_decode($contents[2]->layout, true, 512, JSON_THROW_ON_ERROR);
    $qrCodes = json_decode($contents[3]->layout, true, 512, JSON_THROW_ON_ERROR);
    $allElements = json_decode($contents[4]->layout, true, 512, JSON_THROW_ON_ERROR);
    expect($barcodes['elements'])->toHaveCount(12)
        ->and($barcodes['elements'][0]['settings']['value'])->toBe('977362732625')
        ->and($qrCodes['elements'])->toHaveCount(12)
        ->and($qrCodes['elements'][0]['settings']['value'])->toBe('Hallo Welt')
        ->and($allElements['elements'])->toHaveCount(7)
        ->and($allElements['elements'][2]['settings']['url'])->toBe('https://picsum.photos/300/200');
    $this->assertDatabaseCount('content_identifiers', 5);
    $this->assertDatabaseCount('content_user', 5);
});

test('repeated database seeding keeps existing content and palettes', function (): void {
    $this->seed(DatabaseSeeder::class);
    DB::table('contents')->where('content_id', 1)->update(['name' => 'Changed']);
    $redId = DB::table('logical_colors')->where('name', 'red')->value('id');
    DB::table('content_logical_color')->where('content_id', '01m8xsa1679s97emecfhtz0sv6')->where('logical_color_id', $redId)->delete();

    $this->seed(DatabaseSeeder::class);

    $this->assertDatabaseHas('contents', ['content_id' => 1, 'name' => 'Changed']);
    $this->assertDatabaseCount('contents', 5);
    $this->assertDatabaseCount('content_identifiers', 5);
    $this->assertDatabaseCount('content_logical_color', 9);
    $this->assertDatabaseCount('content_user', 5);
});
