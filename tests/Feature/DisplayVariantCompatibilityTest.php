<?php

declare(strict_types=1);

use App\Exceptions\DisplayDimensionsIncompatible;
use App\Models\Content;
use App\Models\LogicalColor;
use App\Services\Display\DisplayVariantCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

function contentForDisplayCompatibility(int $rotation): Content
{
    $content = Content::factory()->create([
        'base_width' => 4, 'base_height' => 2, 'rotation' => $rotation, 'layout' => ['elements' => []],
    ]);
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => '#000000']);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $black->id]);

    return $content;
}

test('display variants require exact dimensions in the rotated orientation', function (int $rotation, int $width, int $height): void {
    Storage::fake();
    $content = contentForDisplayCompatibility($rotation);
    $cache = resolve(DisplayVariantCache::class);

    $variant = $cache->generate($content, $width, $height, ['black', 'red'], ['#000000', '#FF0000']);
    expect(substr($cache->body($variant), 0, 5))->toBe(pack('nnC', $width, $height, 2));
    expect(fn () => $cache->generate($content, $width + 1, $height, ['black'], ['#000000']))
        ->toThrow(DisplayDimensionsIncompatible::class);
})->with([
    '0 degrees' => [0, 4, 2],
    '90 degrees' => [90, 2, 4],
    '180 degrees' => [180, 4, 2],
    '270 degrees' => [270, 2, 4],
]);

test('display variants reject displays missing a content color', function (): void {
    Storage::fake();
    $content = contentForDisplayCompatibility(0);

    expect(fn () => resolve(DisplayVariantCache::class)->generate($content, 4, 2, ['red'], ['#FF0000']))
        ->toThrow(DisplayDimensionsIncompatible::class);
});
