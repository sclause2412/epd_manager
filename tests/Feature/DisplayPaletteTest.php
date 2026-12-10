<?php

declare(strict_types=1);

use App\Services\Rendering\Colors\DisplayPalette;
use App\Services\Rendering\Colors\ElementDither;
use App\Services\Rendering\Colors\PerceptualColor;

test('CIEDE2000 matches independent reference values', function (array $first, array $second, float $expected): void {
    expect(PerceptualColor::deltaE2000($first, $second))->toEqualWithDelta($expected, 0.00005);
})->with([
    [[50.0, 2.6772, -79.7751], [50.0, 0.0, -82.7485], 2.0425],
    [[50.0, 0.0, 0.0], [50.0, -1.0, 2.0], 2.3669],
    [[50.0, 2.4900, -0.0010], [50.0, -2.4900, 0.0011], 7.2195],
    [[60.2574, -34.0099, 36.2677], [60.4626, -34.1751, 39.4387], 1.2644],
]);

test('palette mapping keeps exact colors and applies the ordered matrix to intermediate colors', function (): void {
    $palette = new DisplayPalette(['#FFFFFF', '#000000']);
    $dithered = [];
    for ($y = 0; $y < 4; $y++) {
        for ($x = 0; $x < 4; $x++) {
            $dithered[] = $palette->ordered(0x808080, $x, $y);
            expect($palette->ordered(0xFFFFFF, $x, $y))->toBe(0);
            expect($palette->ordered(0x000000, $x, $y))->toBe(1);
        }
    }

    expect($palette->nearest(0xFFFFFF))->toBe(0)
        ->and($palette->nearest(0x000000))->toBe(1)
        ->and($dithered)->toBe([1, 0, 1, 0, 0, 1, 0, 1, 1, 0, 1, 0, 0, 0, 0, 1])
        ->and($palette->ordered(0x808080, 0, 0))->toBe($palette->ordered(0x808080, 4, 4));
});

test('palette mapping handles a single background color', function (): void {
    $palette = new DisplayPalette(['#FFFFFF']);

    expect($palette->ordered(0x123456, 0, 0))->toBe(0);
});

test('palette membership distinguishes exact colors from nearby colors', function (): void {
    $palette = new DisplayPalette(['#FFFFFF', '#000000', '#FF0000']);

    expect($palette->contains(0xFF0000))->toBeTrue()
        ->and($palette->contains(0xFE0000))->toBeFalse();
});

test('perceptual color distance handles two achromatic colors', function (): void {
    expect(PerceptualColor::deltaE2000([50.0, 0.0, 0.0], [50.0, 0.0, 0.0]))->toBe(0.0);
});

test('perceptual color distance handles hue differences greater than 180 degrees symmetrically', function (): void {
    $first = [50.0, 1.0, 0.0];
    $second = [50.0, -1.0, -1.0];

    expect(PerceptualColor::deltaE2000($first, $second))
        ->toEqualWithDelta(PerceptualColor::deltaE2000($second, $first), 0.00005)
        ->toBeGreaterThan(0.0);
});

test('each dithering method is deterministic and produces both palette colors for mid gray', function (string $method): void {
    $palette = new DisplayPalette(['#FFFFFF', '#000000']);
    $render = function () use ($method, $palette): array {
        $dither = new ElementDither(32, 32, str_repeat(pack('V', 1), 32 * 32));
        $pixels = [];
        for ($y = 0; $y < 32; $y++) {
            for ($x = 0; $x < 32; $x++) {
                $pixels[] = $dither->color(0x808080, $x, $y, 1, $palette, $method);
            }
        }

        return $pixels;
    };

    $pixels = $render();

    expect(array_unique($pixels))->toContain(0x000000, 0xFFFFFF)
        ->and($render())->toBe($pixels);
})->with(['blue-noise', 'floyd-steinberg', 'ordered', 'atkinson', 'jarvis', 'stucki']);

test('error diffusion does not cross element boundaries', function (string $method): void {
    $palette = new DisplayPalette(['#FFFFFF', '#000000']);
    $separate = new ElementDither(2, 1, pack('V2', 1, 2));
    $separate->color(0x808080, 0, 0, 1, $palette, $method);
    $second = $separate->color(0x808080, 1, 0, 2, $palette, $method);

    expect($second)->toBe($palette->rgb($palette->nearest(0x808080)));
})->with(['floyd-steinberg', 'atkinson', 'jarvis', 'stucki']);

test('blue noise does not use the Bayer pattern and avoids isolated adjacent dark pixels at low density', function (): void {
    $palette = new DisplayPalette(['#FFFFFF', '#000000']);
    $owners = str_repeat(pack('V', 1), 32 * 32);
    $blue = new ElementDither(32, 32, $owners);
    $bayer = new ElementDither(32, 32, $owners);
    $pixels = [];
    $ordered = [];
    for ($y = 0; $y < 32; $y++) {
        for ($x = 0; $x < 32; $x++) {
            $pixels[] = $blue->color(0xD0D0D0, $x, $y, 1, $palette, 'blue-noise');
            $ordered[] = $bayer->color(0xD0D0D0, $x, $y, 1, $palette, 'ordered');
        }
    }
    $dark = count(array_filter($pixels, static fn (int $color): bool => $color === 0));
    $adjacent = 0;
    for ($y = 0; $y < 32; $y++) {
        for ($x = 0; $x < 32; $x++) {
            if ($pixels[$y * 32 + $x] === 0 && $pixels[$y * 32 + (($x + 1) % 32)] === 0) {
                $adjacent++;
            }
        }
    }

    expect($pixels)->not->toBe($ordered)
        ->and($dark)->toBeGreaterThan(0)
        ->and($adjacent)->toBeLessThan($dark / 2);
});
