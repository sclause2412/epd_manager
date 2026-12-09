<?php

declare(strict_types=1);

use App\Models\Content;
use App\Services\Epd2\DisplayRasterEncoder;
use App\Services\Epd2\Epd2Encoder;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\DisplayBarcodeComposer;
use App\Services\Rendering\Raster\RasterPainter;

test('display raster encoding preserves rotation and leaves unknown color planes empty', function (): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(3, 2, false);
    $painter->line($image, 0, 0, 0, 0, 'black');
    $painter->line($image, 1, 0, 1, 0, 'red');
    $painter->line($image, 1, 1, 1, 1, 'black');
    $painter->line($image, 2, 1, 2, 1, 'red');

    $binary = resolve(DisplayRasterEncoder::class)->encode(
        $image->png(), 2, 3, 90, '#FFFFFF', ['#000000', null, '#FF0000'], false,
    );

    expect($binary)->toBe("\x00\x02\x00\x03\x03\x18\x00\x06");
});

test('display raster encoding applies ordered dithering before rotation', function (): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(4, 4, false);
    $painter->shape($image, 'rectangle', '#808080', '#808080', 0, []);

    $binary = resolve(DisplayRasterEncoder::class)->encode(
        $image->png(), 4, 4, 90, '#FFFFFF', ['#000000'], true,
    );

    expect($binary)->toBe("\x00\x04\x00\x04\x01\x5A\x52");
});

test('legacy raster layers are reduced in display order and reject invalid data', function (): void {
    $painter = resolve(RasterPainter::class);
    $base = $painter->canvas(4, 4, false)->png();
    $layer = $painter->canvas(4, 4, false);
    $painter->shape($layer, 'rectangle', '#808080', '#808080', 0, []);
    $composer = resolve(DisplayBarcodeComposer::class);

    $image = $composer->compose($base, 4, 4, [['type' => 'raster', 'png' => base64_encode($layer->png())]], ['#FFFFFF', '#000000'], true);

    expect([$image->rgb(0, 0), $image->rgb(1, 0)])->toBe([0x000000, 0xFFFFFF]);
    expect(fn () => $composer->compose($base, 4, 4, [['type' => 'raster', 'png' => '%%%']], ['#FFFFFF', '#000000'], false))
        ->toThrow(RuntimeException::class, 'The saved display layer is invalid.');
});

test('element dithering produces the same pixels in preview and EPD2 output', function (string $method): void {
    $content = Content::factory()->make([
        'base_width' => 16, 'base_height' => 16,
        'layout' => ['elements' => [[
            'type' => 'shape', 'width' => 16, 'height' => 16,
            'settings' => ['fill_color' => '#808080', 'stroke_width' => 0, 'dithering' => $method],
        ]]],
    ]);
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $encoder = resolve(DisplayRasterEncoder::class);
    $stages = $encoder->previewStages($snapshot->png, 16, 16, 0, ['#FFFFFF', '#000000'], false, $snapshot->layers);
    $preview = resolve(RasterPainter::class)->readBinary($stages['composite']);
    $expected = resolve(Epd2Encoder::class)->encode($preview, 1, fn (int $rgb): ?int => $rgb === 0 ? 0 : null);

    expect($encoder->encode($snapshot->png, 16, 16, 0, '#FFFFFF', ['#000000'], false, layers: $snapshot->layers))->toBe($expected);
})->with(['blue-noise', 'floyd-steinberg', 'ordered', 'atkinson', 'jarvis', 'stucki']);

test('a background color plane remains empty without affecting dithering', function (): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(4, 4, false);
    $painter->shape($image, 'rectangle', '#808080', '#808080', 0, []);

    $binary = resolve(DisplayRasterEncoder::class)->encode(
        $image->png(), 4, 4, 0, 'white', ['white', 'black'], true,
    );

    expect($binary)->toBe("\x00\x04\x00\x04\x02\x00\x00\xA5\x85");
});

test('explicit V1 and V2 encoders produce their respective EPD2 formats', function (): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(1, 1, false);
    $painter->line($image, 0, 0, 0, 0, 'black');
    $encoder = resolve(DisplayRasterEncoder::class);

    $v1 = $encoder->encodeV1($image->png(), 1, 1, 0, 'white', ['black'], false);
    $v2 = $encoder->encodeV2($image->png(), 1, 1, 0, 'white', ['black'], false);

    expect($v1)->toBe("\x00\x01\x00\x01\x01\x01")
        ->and($v2)->toBe("EPD2\x02\x00\x01\x00\x01\x01\x00\x00\x00\x02\x01\x01");
});

test('display raster encoding rejects invalid versions, color counts, and oversized planes', function (): void {
    $encoder = resolve(DisplayRasterEncoder::class);

    expect(fn (): string => $encoder->encode('not decoded', 1, 1, 0, 'white', [], false))
        ->toThrow(RuntimeException::class, 'Invalid EPD2 color count.');
    expect(fn (): string => $encoder->encode('not decoded', 1, 1, 0, 'white', ['black'], false, 3))
        ->toThrow(RuntimeException::class, 'Invalid EPD2 format version.');
    expect(fn (): string => $encoder->encode(
        'not decoded',
        4000,
        4000,
        0,
        'white',
        array_fill(0, 27, 'black'),
        false,
    ))->toThrow(RuntimeException::class, 'The EPD2 output exceeds the 50 MB limit.');
});
