<?php

declare(strict_types=1);

use App\Services\Rendering\DisplayImageScaler;
use App\Services\Rendering\Raster\RasterPainter;

test('a base image is proportionally scaled and centered on the display background', function (): void {
    $painter = resolve(RasterPainter::class);
    $source = $painter->canvas(4, 2, false);
    $painter->shape($source, 'rectangle', 'red', 'red', 0, []);

    $image = resolve(DisplayImageScaler::class)->scale($source->png(), 8, 8, 0, '#00FF00');

    expect([$image->width(), $image->height()])->toBe([8, 8]);
    expect([$image->rgb(0, 0), $image->rgb(0, 1), $image->rgb(0, 2), $image->rgb(7, 5), $image->rgb(7, 6)])
        ->toBe([0x00FF00, 0x00FF00, 0xFF0000, 0xFF0000, 0x00FF00]);
});

test('display dimensions are transformed into content orientation before scaling', function (): void {
    $painter = resolve(RasterPainter::class);
    $source = $painter->canvas(4, 2, false);
    $painter->shape($source, 'rectangle', 'red', 'red', 0, []);

    $image = resolve(DisplayImageScaler::class)->scale($source->png(), 4, 8, 90, '#00FF00');

    expect([$image->width(), $image->height()])->toBe([8, 4]);
    expect([$image->rgb(0, 0), $image->rgb(7, 3)])->toBe([0xFF0000, 0xFF0000]);
});
