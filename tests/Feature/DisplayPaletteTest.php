<?php

declare(strict_types=1);

use App\Services\Rendering\Colors\DisplayPalette;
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
