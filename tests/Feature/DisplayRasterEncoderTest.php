<?php

declare(strict_types=1);

use App\Models\Content;
use App\Models\LogicalColor;
use App\Services\Epd2\DisplayRasterEncoder;
use App\Services\Epd2\Epd2Encoder;
use App\Services\Images\ContentImages;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\FinishedContentRaster;
use App\Services\Rendering\Raster\RasterImage;
use App\Services\Rendering\Raster\RasterPainter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * @return array{string, array<string, array{name: string, hex: string}>}
 */
function indexedDisplayRaster(): array
{
    $image = imagecreate(3, 2);
    $white = imagecolorallocate($image, 255, 255, 255);
    $black = imagecolorallocate($image, 0, 0, 0);
    $red = imagecolorallocate($image, 255, 0, 0);
    imagefill($image, 0, 0, $white);
    imagesetpixel($image, 0, 0, $black);
    imagesetpixel($image, 1, 0, $red);
    imagesetpixel($image, 1, 1, $black);
    imagesetpixel($image, 2, 1, $red);
    ob_start();
    imagepng($image);
    $png = ob_get_clean();

    return [$png, [
        'white' => ['name' => 'white', 'hex' => '#FFFFFF'],
        'black' => ['name' => 'black', 'hex' => '#000000'],
        'red' => ['name' => 'red', 'hex' => '#FF0000'],
    ]];
}

test('finished raster accepts indexed element layers with transparent pixels', function (): void {
    $image = imagecreate(2, 1);
    $white = imagecolorallocate($image, 255, 255, 255);
    $black = imagecolorallocate($image, 0, 0, 0);
    imagecolortransparent($image, $white);
    imagesetpixel($image, 0, 0, $black);
    ob_start();
    imagepng($image);
    $png = ob_get_clean();
    $canvas = Mockery::mock(RasterImage::class);
    $canvas->shouldReceive('insert')->once();
    $canvas->shouldReceive('png')->once()->andReturn($png);
    $layer = Mockery::mock(RasterImage::class);
    $layer->shouldReceive('width')->andReturn(2);
    $layer->shouldReceive('height')->andReturn(1);
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldReceive('canvas')->twice()->andReturn($canvas, $layer);
    $painter->shouldReceive('shape')->once();
    $this->app->instance(RasterPainter::class, $painter);
    $content = Content::factory()->make(['base_width' => 2, 'base_height' => 1]);
    $palette = [
        'white' => ['name' => 'white', 'hex' => '#FFFFFF'],
        'black' => ['name' => 'black', 'hex' => '#000000'],
    ];
    $element = [
        'type' => 'shape', 'width' => 2, 'height' => 1,
        'settings' => ['shape' => 'rectangle', 'fill_color' => 'black', 'stroke_width' => 0],
    ];

    $result = resolve(FinishedContentRaster::class)->renderWithPixelIndices($content, [$element], $palette, []);

    expect($result['pixelIndices'])->toBe("\x01\x00");
});

test('offset gradients retain distinct color planes when endpoint colors share an RGB value', function (): void {
    $content = Content::factory()->make(['base_width' => 20, 'base_height' => 8]);
    $palette = [
        'white' => ['name' => 'white', 'hex' => '#FFFFFF'],
        'black' => ['name' => 'black', 'hex' => '#000000'],
        'other' => ['name' => 'other', 'hex' => '#000000'],
    ];
    $elements = [[
        'type' => 'shape', 'x' => 5, 'y' => 2, 'width' => 10, 'height' => 4,
        'settings' => [
            'shape' => 'rectangle', 'fill_type' => 'gradient', 'fill_color' => 'black',
            'fill_color_2' => 'other', 'gradient_angle' => 0, 'stroke_width' => 0,
        ],
    ]];
    $png = resolve(FinishedContentRaster::class)->render($content, $elements, $palette, []);

    $binary = resolve(DisplayRasterEncoder::class)->encodeIndexed($png, $palette, ['black', 'other'], 0, 1);

    $leftPixel = 3 * 20 + 6;
    $rightPixel = 3 * 20 + 13;
    expect(ord($binary[5 + intdiv($leftPixel, 8)]) & (1 << ($leftPixel % 8)))->not->toBe(0)
        ->and(ord($binary[5 + 20 + intdiv($leftPixel, 8)]) & (1 << ($leftPixel % 8)))->toBe(0)
        ->and(ord($binary[5 + intdiv($rightPixel, 8)]) & (1 << ($rightPixel % 8)))->toBe(0)
        ->and(ord($binary[5 + 20 + intdiv($rightPixel, 8)]) & (1 << ($rightPixel % 8)))->not->toBe(0);
});

test('display raster encoding preserves rotation and leaves additional planes empty', function (): void {
    [$png, $palette] = indexedDisplayRaster();

    $binary = resolve(DisplayRasterEncoder::class)->encodeIndexed($png, $palette, ['black', 'yellow', 'red'], 90, 1);

    expect($binary)->toBe("\x00\x02\x00\x03\x03\x18\x00\x06");
});

test('display raster encoding follows display color order rather than palette order', function (): void {
    [$png, $palette] = indexedDisplayRaster();

    $binary = resolve(DisplayRasterEncoder::class)->encodeIndexed($png, $palette, ['red', 'black'], 0, 1);

    expect($binary)->toBe("\x00\x03\x00\x02\x02\x22\x11");
});

test('display raster encoding supports V1 and V2 formats', function (): void {
    [$png, $palette] = indexedDisplayRaster();
    $encoder = resolve(DisplayRasterEncoder::class);

    expect($encoder->encodeIndexed($png, $palette, ['black', 'red'], 0, 1))
        ->toBe("\x00\x03\x00\x02\x02\x11\x22")
        ->and($encoder->encodeIndexed($png, $palette, ['black', 'red'], 0, 2))
        ->toBe("EPD2\x02\x00\x03\x00\x02\x02\x00\x00\x00\x02\x01\x11\x00\x00\x00\x02\x01\x22");
});

test('indexed display output preserves rotation and plane order in both EPD2 versions', function (int $rotation, string $dimensions, string $red, string $black, int $version): void {
    [$png, $palette] = indexedDisplayRaster();
    $header = $dimensions."\x03";
    $expected = $version === 1
        ? $header.$red."\x00".$black
        : "EPD2\x02".$header
            ."\x00\x00\x00\x02\x01".$red
            ."\x00\x00\x00\x01\xC1"
            ."\x00\x00\x00\x02\x01".$black;

    $binary = resolve(DisplayRasterEncoder::class)->encodeIndexed($png, $palette, ['red', 'yellow', 'black'], $rotation, $version);

    expect($binary)->toBe($expected);
})->with([
    '0 degrees' => [0, "\x00\x03\x00\x02", "\x22", "\x11"],
    '90 degrees' => [90, "\x00\x02\x00\x03", "\x06", "\x18"],
    '180 degrees' => [180, "\x00\x03\x00\x02", "\x11", "\x22"],
    '270 degrees' => [270, "\x00\x02\x00\x03", "\x18", "\x06"],
])->with([1, 2]);

test('element dithering produces the same pixels in preview and EPD2 output', function (string $method): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 16, 'base_height' => 16]);
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => '#000000']);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $black->id]);
    $painter = resolve(RasterPainter::class);
    $source = $painter->canvas(16, 16, false);
    $painter->shape($source, 'rectangle', '#808080', '#808080', 0, []);
    $asset = resolve(ContentImages::class)->store($content->id, $source->png());
    $content->layout = ['elements' => [[
        'type' => 'image', 'width' => 16, 'height' => 16,
        'settings' => ['asset' => $asset, 'dithering' => $method],
    ]]];
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $preview = $painter->readBinary($snapshot->png);
    $expected = resolve(Epd2Encoder::class)->encode($preview, 1, fn (int $rgb): ?int => $rgb === 0 ? 0 : null);

    expect(resolve(DisplayRasterEncoder::class)->encodeIndexed($snapshot->png, $snapshot->palette, ['black'], 0, 1))
        ->toBe($expected);
})->with(['blue-noise', 'floyd-steinberg', 'ordered', 'atkinson', 'jarvis', 'stucki']);

test('display raster encoding rejects missing colors and invalid versions', function (): void {
    [$png, $palette] = indexedDisplayRaster();
    $encoder = resolve(DisplayRasterEncoder::class);

    expect(fn (): string => $encoder->encodeIndexed($png, $palette, ['black'], 0, 1))
        ->toThrow(RuntimeException::class, 'The display is missing a required content color.');
    expect(fn (): string => $encoder->encodeIndexed($png, $palette, ['black', 'red'], 0, 3))
        ->toThrow(RuntimeException::class, 'Invalid EPD2 format version.');
});

test('display raster encoding rejects non-indexed images and invalid palette indexes', function (): void {
    [$png, $palette] = indexedDisplayRaster();
    $encoder = resolve(DisplayRasterEncoder::class);
    $trueColor = imagecreatetruecolor(1, 1);
    ob_start();
    imagepng($trueColor);
    $trueColorPng = ob_get_clean();

    expect(fn (): string => $encoder->encodeIndexed($trueColorPng, $palette, ['black', 'red'], 0, 1))
        ->toThrow(RuntimeException::class, 'The finished rendering does not have an indexed palette.');
    unset($palette['red']);
    expect(fn (): string => $encoder->encodeIndexed($png, $palette, ['black'], 0, 1))
        ->toThrow(RuntimeException::class, 'The finished rendering has an invalid palette index.');
});
