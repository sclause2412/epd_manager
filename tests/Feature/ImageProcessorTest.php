<?php

declare(strict_types=1);

use App\Services\Epd2\ImageProcessor;
use App\Services\Rendering\ContentLayoutRenderer;
use App\Services\Rendering\Raster\InterventionRasterImage;
use App\Services\Rendering\Raster\RasterPainter;
use App\Support\LogicalColors;
use Illuminate\Support\Facades\File;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageManagerInterface;

test('EPD conversion preserves color planes and bit order across byte boundaries', function (): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(9, 1, false);
    foreach ([0 => 'black', 1 => 'red', 2 => 'yellow', 7 => 'red', 8 => 'black'] as $x => $color) {
        $painter->line($image, $x, 0, $x, 0, $color);
    }
    $path = tempnam(sys_get_temp_dir(), 'epd-test-');
    expect($path)->not->toBeFalse();
    file_put_contents($path, $image->png());

    try {
        $binary = resolve(ImageProcessor::class)->process($path, 9, 1, ['black', 'red', 'yellow']);

        expect($binary)->toBe(pack('nnC', 9, 1, 3)."\x01\x01\x82\x00\x04\x00");
    } finally {
        File::delete($path);
    }
});

test('EPD conversion rejects images with incorrect dimensions', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'epd-test-');
    expect($path)->not->toBeFalse();
    file_put_contents($path, resolve(RasterPainter::class)->canvas(2, 1, false)->png());

    try {
        expect(fn (): string => resolve(ImageProcessor::class)->process($path, 1, 1, ['black']))
            ->toThrow(RuntimeException::class, 'Generated PNG has the wrong dimensions.');
    } finally {
        File::delete($path);
    }
});

test('EPD conversion rejects non-PNG images', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'epd-test-');
    expect($path)->not->toBeFalse();
    $jpeg = resolve(ImageManagerInterface::class)->createImage(1, 1)->fill('#ffffff')->encodeUsingFormat(Format::JPEG);
    file_put_contents($path, (string) $jpeg);

    try {
        expect(fn (): string => resolve(ImageProcessor::class)->process($path, 1, 1, ['black']))
            ->toThrow(RuntimeException::class, 'The raster image is not a PNG.');
    } finally {
        File::delete($path);
    }
});

test('nearest-neighbor resizing preserves pixels when shrinking or enlarging', function (): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(3, 1, false);
    $painter->line($image, 0, 0, 0, 0, 'black');
    $painter->line($image, 1, 0, 1, 0, 'red');
    $painter->line($image, 2, 0, 2, 0, 'yellow');

    $image->resizeNearest(5, 1);
    expect(array_map(fn (int $x): int => $image->rgb($x, 0), range(0, 4)))
        ->toBe([0x000000, 0xFF0000, 0xFF0000, 0xFFFF00, 0xFFFF00]);

    $image->resizeNearest(2, 1);
    expect([$image->rgb(0, 0), $image->rgb(1, 0)])->toBe([0xFF0000, 0xFFFF00]);
});

test('raster opacity supports palette-based GD images', function (): void {
    $image = resolve(RasterPainter::class)->canvas(2, 1, false);
    expect($image)->toBeInstanceOf(InterventionRasterImage::class);
    $native = $image->image()->core()->native();
    expect($native)->toBeInstanceOf(GdImage::class);
    imagetruecolortopalette($native, false, 256);
    $transparent = imagecolorallocatealpha($native, 255, 0, 0, 127);
    imagesetpixel($native, 1, 0, $transparent);

    expect($image->opacity(0, 0))->toBe(1.0)
        ->and($image->opacity(1, 0))->toBe(0.0);
});

test('raster lines handle reversed endpoints and logical colors reject invalid values', function (): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(5, 5, false);

    $painter->line($image, 4, 0, 1, 0, 'black');
    $painter->line($image, 0, 4, 0, 1, 'red');

    expect([$image->rgb(1, 0), $image->rgb(4, 0), $image->rgb(0, 1), $image->rgb(0, 4)])
        ->toBe([0x000000, 0x000000, 0xFF0000, 0xFF0000]);
    expect(fn () => LogicalColors::toHex('not-a-color'))
        ->toThrow(InvalidArgumentException::class, 'Color must be a supported logical color or a six-digit HEX value.');
});

test('nearest rotation preserves exact colors with the optional Imagick driver', function (): void {
    if (! extension_loaded('imagick')) {
        test()->markTestSkipped('Optional Imagick driver is unavailable.');
    }
    $image = new InterventionRasterImage(ImageManager::usingDriver(ImagickDriver::class)->createImage(3, 2)->fill('#ffffff'));
    $painter = resolve(RasterPainter::class);
    $painter->line($image, 0, 0, 0, 0, 'black');
    $painter->line($image, 1, 0, 1, 0, 'red');
    $painter->line($image, 2, 1, 2, 1, 'yellow');

    $image->rotateNearest(90, '#ffffff');

    expect($image->width())->toBe(2)
        ->and($image->height())->toBe(3);
    $pixels = [];
    for ($y = 0; $y < 3; $y++) {
        for ($x = 0; $x < 2; $x++) {
            $pixels[] = $image->image()->colorAt($x, $y)->toHex();
        }
    }
    expect($pixels)->toBe(['ffffff', '000000', 'ffffff', 'ff0000', 'ffff00', 'ffffff']);
});

test('oblique raster lines preserve exact thick pixel runs in both orientations', function (array $line, array $rows): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(7, 7, false);

    $painter->line($image, $line[0], $line[1], $line[2], $line[3], 'black', 2);

    for ($y = 0; $y < 7; $y++) {
        for ($x = 0; $x < 7; $x++) {
            expect($image->rgb($x, $y))->toBe(in_array($x, $rows[$y] ?? [], true) ? 0x000000 : 0xFFFFFF);
        }
    }
})->with([
    'horizontal major axis' => [[1, 1, 5, 3], [0 => [1], 1 => [1, 2, 3], 2 => [2, 3, 4, 5], 3 => [4, 5]]],
    'vertical major axis' => [[1, 1, 3, 5], [1 => [0, 1], 2 => [1, 2], 3 => [1, 2], 4 => [2, 3], 5 => [2, 3]]],
]);

test('batched axis aligned lines retain exact thickness endpoints and clipping', function (array $line, array $bounds): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(7, 7, false);

    $painter->line($image, $line[0], $line[1], $line[2], $line[3], 'black', $line[4]);

    for ($y = 0; $y < 7; $y++) {
        for ($x = 0; $x < 7; $x++) {
            $inside = $x >= $bounds[0] && $x <= $bounds[2] && $y >= $bounds[1] && $y <= $bounds[3];
            expect($image->rgb($x, $y))->toBe($inside ? 0x000000 : 0xFFFFFF);
        }
    }
})->with([
    'reversed horizontal' => [[5, 3, -2, 3, 3], [0, 2, 5, 4]],
    'reversed vertical' => [[3, 6, 3, -2, 2], [2, 0, 3, 6]],
    'clipped thickness' => [[9, -1, -2, -1, 4], [0, 0, 6, 0]],
    'single endpoint' => [[2, 2, 2, 2, 3], [2, 1, 2, 3]],
]);

test('raster shapes default to a solid fill when options are omitted', function (): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(21, 21, false);

    $painter->shape($image, 'rectangle', 'red', 'black', 2, []);

    expect($image->rgb(10, 10))->toBe(0xFF0000)
        ->and($image->rgb(10, 0))->toBe(0x000000);
});

test('raster shapes reject unknown shape types', function (): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(21, 21, false);

    expect(fn () => $painter->shape($image, 'unknown', 'red', 'black', 2, []))
        ->toThrow(RuntimeException::class, 'Invalid raster shape.');
});

test('scaled bitmap text preserves rendered pixels', function (): void {
    $image = resolve(RasterPainter::class)->bitmapText('Hello', 'black');

    $image->resizeNearest(23, 8);

    $pixels = '';
    for ($y = 0; $y < 8; $y++) {
        for ($x = 0; $x < 23; $x++) {
            $pixels .= pack('N', $image->rgb($x, $y));
        }
    }

    expect(hash('sha256', $pixels))->toBe('5bd36ddc7e3e90fb27f7677581b968a61b665a1237ba3a193595270e20717f7a');
});

test('content rendering produces valid PNGs for supported colors', function (array $colors): void {
    $elements = [];
    foreach ($colors as $index => $color) {
        $elements[] = [
            'type' => 'shape',
            'x' => $index * 10,
            'width' => 10,
            'height' => 10,
            'settings' => ['fill_color' => $color, 'stroke_width' => 0],
        ];
    }

    $png = resolve(ContentLayoutRenderer::class)->render($elements, 120, 80);

    expect($png)->toStartWith("\x89PNG\r\n\x1a\n");
})->with([
    'single black color' => [['black']],
    'single red color' => [['red']],
    'single yellow color' => [['yellow']],
    'multiple colors' => [['black', 'red']],
]);

test('content rendering rejects invalid dimensions', function (): void {
    expect(fn () => resolve(ContentLayoutRenderer::class)->render([], 0, 80))
        ->toThrow(InvalidArgumentException::class, 'Logical content dimensions must be between 1 and 4000 pixels.');
});

test('pixel reads preserve RGB under transparency and reflect subsequent drawing', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'epd-test-');
    expect($path)->not->toBeFalse();
    file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAMAAAABCAYAAAAb4BS0AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFUlEQVQImWMwCshjuMTl1i5XofEfABhtBFcc1hoEAAAAAElFTkSuQmCC', true));
    $painter = resolve(RasterPainter::class);

    try {
        $image = $painter->readPng($path);
        expect([$image->rgb(0, 0), $image->rgb(1, 0), $image->rgb(2, 0)])
            ->toBe([0x32506E, 0xD20A46, 0x1E7828]);

        $original = resolve(ImageManagerInterface::class)->decodePath($path);
        $image->resizeNearest(6, 1);
        $decoded = resolve(ImageManagerInterface::class)->decodeBinary($image->png());
        expect($decoded->colorAt(0, 0)->isClear())->toBeTrue();
        expect($decoded->colorAt(2, 0)->alpha()->value())->toBe($original->colorAt(1, 0)->alpha()->value());
        expect([$image->rgb(2, 0), $image->rgb(4, 0)])->toBe([0xD20A46, 0x1E7828]);

        $painter->line($image, 4, 0, 4, 0, 'black');
        expect($image->rgb(4, 0))->toBe(0);

        $image->rotate(90, '#ffffff');
        expect($image->width())->toBe(1);
        expect($image->height())->toBe(6);
        expect($image->rgb(0, 4))->toBe(0);
    } finally {
        File::delete($path);
    }
});
