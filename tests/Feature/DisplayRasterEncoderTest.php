<?php

declare(strict_types=1);

use App\Services\Epd2\DisplayRasterEncoder;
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
