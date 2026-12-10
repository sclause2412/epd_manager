<?php

declare(strict_types=1);

use App\Models\Content;
use App\Models\LogicalColor;
use App\Models\User;
use App\Services\Images\ContentImages;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\PreviewImageStore;
use App\Services\Rendering\Raster\RasterPainter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** @return array{Content, LogicalColor, LogicalColor, LogicalColor} */
function displayPreviewContent(int $width, int $height): array
{
    $content = Content::factory()->create(['base_width' => $width, 'base_height' => $height]);
    $white = LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => '#000000']);
    $red = LogicalColor::factory()->create(['name' => 'red', 'reference_hex' => '#FF0000']);
    DB::table('content_logical_color')->insert([
        ['content_id' => $content->id, 'logical_color_id' => $black->id],
        ['content_id' => $content->id, 'logical_color_id' => $red->id],
    ]);

    return [$content, $white, $black, $red];
}

test('cached preview images remain readable', function (): void {
    $user = User::factory()->create();
    $content = Content::factory()->create();
    $png = resolve(RasterPainter::class)->canvas(1, 1, false)->png();
    $token = str_repeat('a', 64);
    Cache::put('content-rendered-preview.'.$token, [
        'content_id' => $content->id, 'user_id' => $user->id, 'png' => base64_encode($png),
    ], 60);

    expect(resolve(PreviewImageStore::class)->get($content->id, $user->id, $token))->toBe($png);
});

test('corrupt cached preview image data is not returned', function (string $encoded): void {
    $token = str_repeat('a', 64);
    Cache::put('content-rendered-preview.'.$token, [
        'content_id' => 'content', 'user_id' => 'user', 'png' => $encoded, 'layers' => '[]',
    ], 60);
    $store = resolve(PreviewImageStore::class);

    expect($store->get('content', 'user', $token))->toBeNull();
})->with(['invalid base64' => '%%%!', 'not a PNG' => 'dGVzdA==']);

test('text and icons with available colors never introduce another foreground color', function (string $type, string $color, string $method): void {
    $settings = match ($type) {
        'text' => ['text' => 'Aa', 'dithering' => $method],
        'datetime' => ['date_time_value' => 'date', 'date_time_format' => 'Y-m-d', 'dithering' => $method],
        'icon' => ['icon' => 'house', 'dithering' => $method],
    };
    [$content, , $black, $red] = displayPreviewContent(80, 40);
    $content->layout = ['elements' => [[
        'type' => $type, 'width' => 75, 'height' => 35, 'rotation' => 8,
        'settings' => $settings, 'style' => ['color' => $color === '#000000' ? $black->id : $red->id, 'font_size' => 24],
    ]]];
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $image = resolve(RasterPainter::class)->readBinary($snapshot->png);
    $colors = [];
    for ($y = 0; $y < $image->height(); $y++) {
        for ($x = 0; $x < $image->width(); $x++) {
            $colors[$image->rgb($x, $y)] = true;
        }
    }

    expect(array_keys($colors))->toContain(0xFFFFFF, (int) hexdec(substr($color, 1)))
        ->and(array_diff(array_keys($colors), [0xFFFFFF, (int) hexdec(substr($color, 1))]))->toBeEmpty();
})->with(['text', 'datetime', 'icon'])->with(['#000000', '#FF0000'])->with(['none', 'blue-noise']);

test('image palette restriction uses the selected display color and background', function (string $mode, string $method, string $selected): void {
    Storage::fake('local');
    [$content, $white, , $red] = displayPreviewContent(12, 12);
    $painter = resolve(RasterPainter::class);
    $source = $painter->canvas(12, 12, false);
    $painter->shape($source, 'rectangle', '#808080', '#808080', 0, []);
    $path = resolve(ContentImages::class)->store($content->id, $source->png());
    $content->layout = ['elements' => [[
        'type' => 'image', 'width' => 12, 'height' => 12,
        'settings' => ['asset' => $path, 'palette_mode' => $mode, 'palette_color' => $selected === '#FFFFFF' ? $white->id : $red->id, 'dithering' => $method],
    ]]];
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $image = $painter->readBinary($snapshot->png);
    $colors = [];
    for ($y = 0; $y < 12; $y++) {
        for ($x = 0; $x < 12; $x++) {
            $colors[$image->rgb($x, $y)] = true;
        }
    }

    if ($mode === 'single' && $selected === '#FFFFFF') {
        expect(array_keys($colors))->toBe([0xFFFFFF]);
    } elseif ($mode === 'single') {
        expect(array_keys($colors))->toContain(0xFF0000);
        expect(array_diff(array_keys($colors), [0xFFFFFF, 0xFF0000]))->toBeEmpty();
    } else {
        expect(array_diff(array_keys($colors), [0xFFFFFF, 0x000000, 0xFF0000]))->toBeEmpty();
    }
})->with(['all', 'single'])->with(['none', 'blue-noise', 'floyd-steinberg'])->with(['#F01010', '#FFFFFF']);

test('transparent image pixels preserve underlying elements for every dithering method', function (string $method): void {
    Storage::fake('local');
    [$content, , $black, $red] = displayPreviewContent(12, 8);
    $painter = resolve(RasterPainter::class);
    $source = $painter->canvas(8, 4, true);
    $tile = $painter->canvas(2, 4, false);
    $painter->shape($tile, 'rectangle', '#808080', '#808080', 0, []);
    $source->insert($tile, 0, 0);
    $source->insert($tile, 4, 0);
    $path = resolve(ContentImages::class)->store($content->id, $source->png());
    $content->layout = ['elements' => [
        ['type' => 'shape', 'width' => 12, 'height' => 8, 'settings' => ['fill_color' => $red->id, 'stroke_width' => 0]],
        ['type' => 'image', 'x' => 2, 'y' => 2, 'width' => 8, 'height' => 4, 'settings' => [
            'asset' => $path, 'palette_mode' => 'single', 'palette_color' => $black->id, 'dithering' => $method,
        ]],
    ]];

    $image = $painter->readBinary(resolve(BaseContentRenderer::class)->previewSnapshot($content)->png);

    for ($y = 0; $y < 4; $y++) {
        expect($image->rgb(4, $y + 2))->toBe(0xFF0000)
            ->and($image->rgb(5, $y + 2))->toBe(0xFF0000)
            ->and($image->rgb(8, $y + 2))->toBe(0xFF0000)
            ->and($image->rgb(9, $y + 2))->toBe(0xFF0000);
        foreach ([0, 1, 4, 5] as $x) {
            expect($image->rgb($x + 2, $y + 2))->toBeIn([0x000000, 0xFFFFFF]);
        }
    }
})->with(['none', 'blue-noise', 'ordered', 'floyd-steinberg', 'atkinson', 'jarvis', 'stucki']);

test('shape outlines use one nearest color even when fill dithering is enabled', function (): void {
    [$content, , $black] = displayPreviewContent(40, 40);
    $content->layout = ['elements' => [[
        'type' => 'shape', 'width' => 40, 'height' => 40, 'rotation' => 13,
        'settings' => ['shape' => 'line', 'stroke_width' => 3, 'stroke_color' => $black->id, 'dithering' => 'blue-noise'],
    ]]];
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $image = resolve(RasterPainter::class)->readBinary($snapshot->png);
    $colors = [];
    for ($y = 0; $y < 40; $y++) {
        for ($x = 0; $x < 40; $x++) {
            $colors[$image->rgb($x, $y)] = true;
        }
    }

    expect(array_keys($colors))->toContain(0x000000, 0xFFFFFF)
        ->and(array_keys($colors))->not->toContain(0xFF0000);
});

test('rotated filled shapes do not dither their outlines', function (string $shape): void {
    [$content, $white, $black] = displayPreviewContent(40, 40);
    $content->layout = ['elements' => [[
        'type' => 'shape', 'width' => 30, 'height' => 30, 'x' => 5, 'y' => 5, 'rotation' => 13,
        'settings' => ['shape' => $shape, 'fill_color' => $white->id, 'stroke_width' => 3, 'stroke_color' => $black->id, 'dithering' => 'blue-noise'],
    ]]];
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $image = resolve(RasterPainter::class)->readBinary($snapshot->png);
    $colors = [];
    for ($y = 0; $y < 40; $y++) {
        for ($x = 0; $x < 40; $x++) {
            $colors[$image->rgb($x, $y)] = true;
        }
    }

    expect(array_keys($colors))->toContain(0x000000, 0xFFFFFF)
        ->and(array_keys($colors))->not->toContain(0xFF0000);
})->with(['circle', 'rectangle', 'polygon', 'star']);

test('display composition supports more than 255 element layers', function (): void {
    [$content, , $black] = displayPreviewContent(1, 1);
    $content->layout = ['elements' => array_fill(0, 256, [
        'type' => 'shape', 'width' => 1, 'height' => 1,
        'settings' => ['fill_color' => $black->id, 'stroke_width' => 0],
    ])];
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);

    expect(resolve(RasterPainter::class)->readBinary($snapshot->png)->rgb(0, 0))->toBe(0x000000);
});

test('text preserves the existing background beneath transparent glyph edges', function (): void {
    [$content, , $black, $red] = displayPreviewContent(60, 30);
    $content->layout = ['elements' => [
        ['type' => 'shape', 'width' => 60, 'height' => 30, 'settings' => ['stroke_width' => 0, 'fill_color' => $red->id]],
        ['type' => 'text', 'width' => 60, 'height' => 30, 'settings' => ['text' => 'Text'], 'style' => ['color' => $black->id]],
    ]];
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $image = resolve(RasterPainter::class)->readBinary($snapshot->png);
    $colors = [];
    for ($y = 0; $y < 30; $y++) {
        for ($x = 0; $x < 60; $x++) {
            $colors[$image->rgb($x, $y)] = true;
        }
    }

    expect(array_keys($colors))->toContain(0x000000, 0xFF0000)
        ->and(array_keys($colors))->not->toContain(0xFFFFFF);
});
