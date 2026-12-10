<?php

declare(strict_types=1);

use App\Services\Elements\BarcodePattern;
use App\Services\Elements\QrCodeMatrix;
use App\Services\Elements\QrCodePayload;
use App\Services\Fonts\LucideFont;
use App\Services\Images\ContentImages;
use App\Services\Rendering\ContentLayoutRenderer;
use App\Services\Rendering\Raster\InterventionRasterPainter;
use App\Services\Rendering\Raster\RasterImage;
use App\Services\Rendering\Raster\RasterPainter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Interfaces\ImageManagerInterface;

test('rendering a region preserves the corresponding pixels of the complete canvas', function (array $element, array $region): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $painter = resolve(RasterPainter::class);
    $full = $painter->readBinary($renderer->render([$element], 80, 60, transparent: true));

    $cropped = $painter->readBinary($renderer->render([$element], 80, 60, transparent: true, region: $region));

    [$left, $top, $width, $height] = $region;
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            expect($cropped->rgb($x, $y))->toBe($full->rgb($x + $left, $y + $top))
                ->and($cropped->opacity($x, $y))->toBe($full->opacity($x + $left, $y + $top));
        }
    }
})->with([
    'rotated shape' => [[
        'type' => 'shape', 'x' => 33.5, 'y' => 29.5, 'width' => 22, 'height' => 18, 'anchor' => 'center', 'rotation' => 17,
        'settings' => ['fill_color' => '#FF0000', 'stroke_color' => '#000000', 'stroke_width' => 2],
    ], [16, 14, 35, 32]],
    'partially clipped shape' => [[
        'type' => 'shape', 'x' => -0.5, 'y' => 15.5, 'width' => 16, 'height' => 12, 'anchor' => 'center', 'rotation' => 12,
        'settings' => ['fill_color' => '#000000', 'stroke_width' => 0],
    ], [0, 5, 15, 22]],
    'rotated QR code' => [[
        'type' => 'qr', 'x' => 40.5, 'y' => 30.5, 'width' => 40, 'height' => 40, 'anchor' => 'center', 'rotation' => 17,
        'settings' => ['value' => 'region', 'color' => '#000000'],
    ], [12, 2, 56, 56]],
]);

test('QR payloads encode each supported type', function (array $settings, string $expected): void {
    expect(QrCodePayload::make($settings))->toBe($expected);
})->with([
    'legacy text' => [['value' => "Grüße\nWelt"], "Grüße\nWelt"],
    'url' => [['qr_type' => 'url', 'qr_data' => ['url' => 'https://example.test/a?b=1']], 'https://example.test/a?b=1'],
    'call' => [['qr_type' => 'call', 'qr_data' => ['phone' => '+43 (123) 456-789']], 'tel:+43123456789'],
    'geo' => [['qr_type' => 'geo', 'qr_data' => ['latitude' => '-12.5', 'longitude' => '0']], 'geo:-12.5,0'],
    'vcard' => [
        ['qr_type' => 'vcard', 'qr_data' => ['first_name' => 'Ada', 'last_name' => 'Doe, Jr.', 'organization' => "A;B\nC", 'phone' => '+123', 'email' => 'ada@example.test', 'url' => 'https://example.test/a;b,c']],
        "BEGIN:VCARD\r\nVERSION:3.0\r\nN:Doe\\, Jr.;Ada;;;\r\nFN:Ada Doe\\, Jr.\r\nORG:A\\;B\\nC\r\nTEL:+123\r\nEMAIL:ada@example.test\r\nURL:https://example.test/a;b,c\r\nEND:VCARD",
    ],
    'event' => [
        ['qr_type' => 'event', 'qr_data' => ['title' => 'Team, meeting', 'start' => '2026-12-02T09:30', 'end' => '2026-12-02T10:30', 'location' => 'Room; 1', 'description' => "One\nTwo"]],
        "BEGIN:VEVENT\r\nSUMMARY:Team\\, meeting\r\nDTSTART:20261202T093000\r\nDTEND:20261202T103000\r\nLOCATION:Room\\; 1\r\nDESCRIPTION:One\\nTwo\r\nEND:VEVENT",
    ],
    'wifi' => [
        ['qr_type' => 'wifi', 'qr_data' => ['ssid' => 'A;B', 'security' => 'WPA', 'password' => 'p:a\\ss"word', 'hidden' => true]],
        'WIFI:T:WPA;S:A\\;B;P:p\\:a\\\\ss\\"word;H:true;;',
    ],
    'open wifi' => [
        ['qr_type' => 'wifi', 'qr_data' => ['ssid' => 'Guest', 'security' => 'nopass', 'password' => 'old', 'hidden' => false]],
        'WIFI:T:nopass;S:Guest;H:false;;',
    ],
]);

test('structured QR data is rendered as its encoded payload', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $structured = ['type' => 'qr', 'width' => 160, 'height' => 160, 'settings' => [
        'qr_type' => 'call', 'qr_data' => ['phone' => '+43 123'],
    ]];
    $plain = $structured;
    $plain['settings'] = ['value' => 'tel:+43123'];

    expect($renderer->render([$structured], 160, 160))->toBe($renderer->render([$plain], 160, 160));
});

test('indexed image layers preserve transparency when composited', function (): void {
    $indexed = imagecreate(2, 1);
    $transparent = imagecolorallocate($indexed, 255, 255, 255);
    $black = imagecolorallocate($indexed, 0, 0, 0);
    imagecolortransparent($indexed, $transparent);
    imagesetpixel($indexed, 0, 0, $black);
    ob_start();
    imagepng($indexed);
    $png = ob_get_clean();
    $source = Mockery::mock(RasterImage::class);
    $source->shouldReceive('png')->once()->andReturn($png);
    $source->shouldReceive('width')->andReturn(2);
    $source->shouldReceive('height')->andReturn(1);
    $delegate = resolve(InterventionRasterPainter::class);
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldReceive('canvas')->andReturnUsing($delegate->canvas(...));
    $painter->shouldReceive('readBinary')->andReturnUsing(
        fn (string $bytes): RasterImage => $bytes === $png ? $source : $delegate->readBinary($bytes),
    );
    $this->app->instance(RasterPainter::class, $painter);
    $element = ['type' => 'image', 'width' => 2, 'height' => 1, 'settings' => ['mode' => 'none']];

    $rendered = resolve(ContentLayoutRenderer::class)->render(
        [$element], 2, 1, resolvedImages: [['image' => $png, 'warning' => null]], transparent: true,
    );

    $result = $delegate->readBinary($rendered);
    expect($result->rgb(0, 0))->toBe(0)
        ->and($result->opacity(0, 0))->toBe(1.0)
        ->and($result->opacity(1, 0))->toBe(0.0);
});

test('the QR raster helper scales and positions the encoded code on the requested canvas', function (): void {
    $element = [
        'width' => 40, 'height' => 40, 'x' => 10, 'y' => 10,
        'settings' => ['value' => 'display code'],
    ];

    $image = resolve(ContentLayoutRenderer::class)->displayQr($element, 60, 60, 120, 120, '#000000', '#FFFFFF');
    $darkPixels = 0;
    for ($y = 0; $y < $image->height(); $y++) {
        for ($x = 0; $x < $image->width(); $x++) {
            $darkPixels += $image->opacity($x, $y) > 0 && $image->rgb($x, $y) === 0 ? 1 : 0;
        }
    }

    expect($image->width())->toBe(120)
        ->and($image->height())->toBe(120)
        ->and($darkPixels)->toBeGreaterThan(0)
        ->and($image->opacity(0, 0))->toBe(0.0);
});

test('empty QR content leaves underlying elements unchanged', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $shape = ['type' => 'shape', 'width' => 40, 'height' => 40, 'settings' => ['fill_color' => '#FF0000', 'stroke_width' => 0]];
    $emptyQr = ['type' => 'qr', 'width' => 40, 'height' => 40, 'settings' => ['value' => '']];

    $original = $renderer->render([$shape], 40, 40);

    expect(resolve(ImageManagerInterface::class)->decodeBinary($original)->colorAt(20, 20)->toHex())->toBe('ff0000')
        ->and($renderer->render([$shape, $emptyQr], 40, 40))->toBe($original);
});

test('QR payload rejects malformed field types', function (array $settings, string $field): void {
    try {
        QrCodePayload::make($settings);
        $this->fail('Invalid QR data was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }
})->with([
    'invalid QR type' => [['qr_type' => 'unknown'], 'type'],
    'invalid text field' => [['qr_type' => 'call', 'qr_data' => ['phone' => ['123']]], 'data.phone'],
    'invalid coordinate field' => [['qr_type' => 'geo', 'qr_data' => ['latitude' => true, 'longitude' => 0]], 'data.latitude'],
    'stringable email' => [['qr_type' => 'vcard', 'qr_data' => ['first_name' => 'Ada', 'email' => new class
    {
        public function __toString(): string
        {
            return 'ada@example.test';
        }
    }]], 'data.email'],
]);

test('QR codes render with a white quiet zone and the encoded module pattern', function (): void {
    $value = 'https://example.test/display';
    $size = 140;
    $matrix = QrCodeMatrix::fromValue($value);
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'qr',
        'width' => $size,
        'height' => $size,
        'settings' => ['value' => $value],
    ]], $size, $size));
    $totalModules = $matrix->getWidth() + 8;
    $moduleSize = intdiv($size, $totalModules);
    $offset = intdiv($size - $moduleSize * $totalModules, 2);

    expect($image->colorAt(0, 0)->toHex())->toBe('ffffff')
        ->and($image->colorAt($size - 1, $size - 1)->toHex())->toBe('ffffff');

    for ($y = 0; $y < $matrix->getHeight(); $y++) {
        for ($x = 0; $x < $matrix->getWidth(); $x++) {
            $pixelX = $offset + ($x + 4) * $moduleSize + intdiv($moduleSize, 2);
            $pixelY = $offset + ($y + 4) * $moduleSize + intdiv($moduleSize, 2);
            $expected = $matrix->get($x, $y) === 1 ? '000000' : 'ffffff';

            expect($image->colorAt($pixelX, $pixelY)->toHex())->toBe($expected);
        }
    }
});

test('QR colors and inversion apply to modules and the quiet zone', function (string $color, bool|string $inverted, string $foreground, string $background): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'qr',
        'width' => 145,
        'height' => 145,
        'settings' => ['value' => 'hello', 'color' => $color, 'inverted' => $inverted],
    ]], 145, 145));

    expect($image->colorAt(0, 0)->toHex())->toBe($background)
        ->and($image->colorAt(144, 144)->toHex())->toBe($background)
        ->and($image->colorAt(22, 22)->toHex())->toBe($foreground)
        ->and($image->colorAt(57, 22)->toHex())->toBe($background);
})->with([
    'hex color' => ['#1267AB', false, '1267ab', 'ffffff'],
    'logical color inverted' => ['red', true, 'ffffff', 'ff0000'],
    'boolean string false' => ['#000000', '0', '000000', 'ffffff'],
    'boolean string true' => ['#000000', '1', 'ffffff', '000000'],
]);

test('legacy QR codes ignore unrelated element style colors', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'qr', 'width' => 145, 'height' => 145,
        'style' => ['color' => '#FF0000'],
        'settings' => ['value' => 'hello'],
    ]], 145, 145));

    expect($image->colorAt(0, 0)->toHex())->toBe('ffffff')
        ->and($image->colorAt(22, 22)->toHex())->toBe('000000');
});

test('QR codes reject invalid inversion settings when rendered', function (mixed $inverted): void {
    expect(fn () => resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'qr', 'width' => 145, 'height' => 145,
        'settings' => ['value' => 'hello', 'inverted' => $inverted],
    ]], 145, 145))->toThrow(RuntimeException::class, 'Invalid QR code inversion.');
})->with(['invalid', null]);

test('QR codes reject invalid colors when rendered', function (): void {
    expect(fn () => resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'qr', 'width' => 145, 'height' => 145,
        'settings' => ['value' => 'hello', 'color' => null],
    ]], 145, 145))->toThrow(RuntimeException::class, 'Invalid QR code color in content layout.');
});

test('QR codes reject values that exceed the encoder byte limit', function (): void {
    expect(fn () => QrCodeMatrix::fromValue(str_repeat('é', 1001)))
        ->toThrow(RuntimeException::class, 'Invalid QR code content.');
});

test('QR codes that cannot fit in their element fail explicitly', function (): void {
    expect(fn () => resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'qr',
        'width' => 20,
        'height' => 20,
        'settings' => ['value' => 'hello'],
    ]], 20, 20))
        ->toThrow(RuntimeException::class, 'The QR code does not fit within its element.');
});

test('barcode patterns encode Code 128, EAN-8, and EAN-13 with quiet zones', function (): void {
    $code128 = BarcodePattern::encode('A', 'code128');
    $ean13 = BarcodePattern::encode('400638133393', 'ean');
    $ean8 = BarcodePattern::encode('9638507', 'ean');

    expect($code128)->toBe(
        str_repeat('0', 10)
        .'11010010000'
        .'10100011000'
        .'10001011000'
        .'1100011101011'
        .str_repeat('0', 10),
    )->and(strlen($ean13))->toBe(117)
        ->and($ean13)->toStartWith(str_repeat('0', 11).'101')
        ->and($ean13)->toEndWith('101'.str_repeat('0', 11))
        ->and(BarcodePattern::encode('4006381333931', 'ean'))->toBe($ean13)
        ->and(BarcodePattern::encode('4006381333931', 'ean13'))->toBe($ean13);
    expect(strlen($ean8))->toBe(81)
        ->and($ean8)->toStartWith(str_repeat('0', 7).'101')
        ->and($ean8)->toEndWith('101'.str_repeat('0', 7))
        ->and(BarcodePattern::humanReadableValue('9638507', 'ean'))->toBe('96385074')
        ->and(BarcodePattern::encode('96385074', 'ean'))->toBe($ean8);
});

test('empty barcode values produce no pattern or guard bars', function (): void {
    expect(BarcodePattern::encode('', 'ean'))->toBe('')
        ->and(BarcodePattern::humanReadableValue('', 'code128'))->toBe('')
        ->and(BarcodePattern::guardRanges('', 'ean'))->toBe([]);
});

test('barcode values longer than 2000 bytes are rejected', function (): void {
    expect(fn () => BarcodePattern::humanReadableValue(str_repeat('A', 2001), 'code128'))
        ->toThrow(ValidationException::class);
});

test('empty barcode elements leave underlying content unchanged', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $shape = ['type' => 'shape', 'width' => 40, 'height' => 40, 'settings' => ['fill_color' => '#FF0000', 'stroke_width' => 0]];
    $emptyBarcode = ['type' => 'barcode', 'width' => 40, 'height' => 40, 'settings' => ['value' => '', 'format' => 'ean']];
    $original = $renderer->render([$shape], 40, 40);

    expect($renderer->render([$shape, $emptyBarcode], 40, 40))->toBe($original);
});

test('barcodes render sharp bars centered inside a white quiet zone', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'barcode',
        'width' => 140,
        'height' => 20,
        'settings' => ['value' => 'A', 'format' => 'code128', 'show_text' => false],
    ]], 140, 20));

    expect($image->colorAt(0, 0)->toHex())->toBe('ffffff')
        ->and($image->colorAt(23, 4)->toHex())->toBe('ffffff')
        ->and($image->colorAt(24, 4)->toHex())->toBe('000000')
        ->and($image->colorAt(28, 4)->toHex())->toBe('ffffff');
});

test('barcode bitmap labels contain only the bar color and white pixels', function (string $format, string $value, int $width): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'barcode', 'width' => $width, 'height' => 80,
        'style' => ['color' => '#1267AB'],
        'settings' => ['value' => $value, 'format' => $format, 'show_text' => true],
    ]], $width, 80));
    $colors = [];
    $labelInk = 0;
    for ($y = 0; $y < 80; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $color = $image->colorAt($x, $y)->toHex();
            $colors[$color] = true;
            if ($y >= 75 && $color === '1267ab') {
                $labelInk++;
            }
        }
    }

    expect(array_keys($colors))->toEqualCanonicalizing(['ffffff', '1267ab'])
        ->and($labelInk)->toBeGreaterThan(0);
})->with([
    'Code 128' => ['code128', '12345', 110],
    'EAN-8' => ['ean', '9638507', 81],
    'EAN-13' => ['ean', '400638133393', 117],
]);

test('barcode labels retain their size when only element height changes', function (string $format, string $value, int $width): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = [
        'type' => 'barcode',
        'width' => $width,
        'height' => 100,
        'settings' => ['value' => $value, 'format' => $format, 'show_text' => true],
    ];
    $short = resolve(ImageManagerInterface::class)->decodeBinary($renderer->render([$element], $width, 100));
    $element['height'] = 160;
    $tall = resolve(ImageManagerInterface::class)->decodeBinary($renderer->render([$element], $width, 160));

    $shortPixels = [];
    $tallPixels = [];
    for ($y = 0; $y < 50; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $shortPixels[] = $short->colorAt($x, 50 + $y)->toHex();
            $tallPixels[] = $tall->colorAt($x, 110 + $y)->toHex();
        }
    }

    expect($shortPixels)->toBe($tallPixels);
})->with([
    'Code 128' => ['code128', '12345', 110],
    'EAN-8' => ['ean', '9638507', 81],
    'EAN-13' => ['ean', '400638133393', 117],
    'wide Code 128' => ['code128', '12345', 600],
    'wide EAN-8' => ['ean', '9638507', 600],
    'wide EAN-13' => ['ean', '400638133393', 600],
]);

test('barcode labels are not shrunk to preserve bars in an element that is too short', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = [
        'type' => 'barcode', 'width' => 140, 'height' => 10,
        'settings' => ['value' => 'A', 'format' => 'code128', 'show_text' => true],
    ];
    $withText = resolve(RasterPainter::class)->readBinary($renderer->render([$element], 140, 10));
    $element['settings']['show_text'] = false;
    $withoutText = resolve(RasterPainter::class)->readBinary($renderer->render([$element], 140, 10));

    expect($withText->rgb(24, 0))->toBe(0xFFFFFF)
        ->and($withoutText->rgb(24, 0))->toBe(0x000000);
});

test('EAN leading digit grows with the barcode module width', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = [
        'type' => 'barcode',
        'width' => 117,
        'height' => 120,
        'settings' => ['value' => '400638133393', 'format' => 'ean', 'show_text' => true],
    ];
    $small = resolve(ImageManagerInterface::class)->decodeBinary($renderer->render([$element], 117, 120));
    $element['width'] = 234;
    $large = resolve(ImageManagerInterface::class)->decodeBinary($renderer->render([$element], 234, 120));
    $smallInk = 0;
    $largeInk = 0;
    for ($y = 95; $y < 120; $y++) {
        for ($x = 0; $x < 22; $x++) {
            if ($x < 11 && $small->colorAt($x, $y)->toHex() !== 'ffffff') {
                $smallInk++;
            }
            if ($large->colorAt($x, $y)->toHex() !== 'ffffff') {
                $largeInk++;
            }
        }
    }

    expect($smallInk)->toBeGreaterThan(0)
        ->and($largeInk)->toBeGreaterThan($smallInk);
});

test('EAN guard bars extend beyond data bars and use the selected color', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'barcode',
        'width' => 234,
        'height' => 60,
        'style' => ['color' => '#1267AB'],
        'settings' => ['value' => '400638133393', 'format' => 'ean', 'show_text' => false],
    ]], 234, 60));

    expect($image->colorAt(22, 55)->toHex())->toBe('1267ab')
        ->and($image->colorAt(114, 55)->toHex())->toBe('1267ab')
        ->and($image->colorAt(206, 55)->toHex())->toBe('1267ab')
        ->and($image->colorAt(34, 55)->toHex())->toBe('ffffff');
});

test('wide barcode labels retain the horizontal stroke of seven at limited element height', function (int $height): void {
    $image = resolve(RasterPainter::class)->readBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'barcode', 'width' => 600, 'height' => $height,
        'settings' => ['value' => '777777777777', 'format' => 'ean', 'show_text' => true],
    ]], 600, $height));
    $rows = [];
    for ($y = $height - 44; $y < $height; $y++) {
        $ink = 0;
        for ($x = 27; $x < 62; $x++) {
            $ink += $image->rgb($x, $y) === 0 ? 1 : 0;
        }
        if ($ink > 0) {
            $rows[] = $ink;
        }
    }

    expect($rows)->not->toBeEmpty()
        ->and($rows[0])->toBeGreaterThanOrEqual(6);
})->with([100, 200]);

test('large barcode labels use scalable monospace glyphs with only solid foreground pixels', function (string $format, string $value, int $width): void {
    $image = resolve(RasterPainter::class)->readBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'barcode', 'width' => $width, 'height' => 160,
        'settings' => ['value' => $value, 'format' => $format, 'show_text' => true],
        'style' => ['color' => '#1267AB'],
    ]], $width, 160));
    $colors = [];
    $inkRows = [];
    $partialBlocks = 0;
    for ($y = 143; $y < 159; $y += 2) {
        for ($x = 0; $x < $width; $x += 2) {
            $ink = 0;
            for ($dy = 0; $dy < 2; $dy++) {
                for ($dx = 0; $dx < 2; $dx++) {
                    $color = $image->rgb($x + $dx, $y + $dy);
                    $colors[$color] = true;
                    if ($color === 0x1267AB) {
                        $ink++;
                        $inkRows[$y + $dy] = true;
                    }
                }
            }
            if ($ink > 0 && $ink < 4) {
                $partialBlocks++;
            }
        }
    }

    expect(array_keys($colors))->toEqualCanonicalizing([0xFFFFFF, 0x1267AB])
        ->and(count($inkRows))->toBeGreaterThanOrEqual(10)
        ->and($partialBlocks)->toBeGreaterThan(0);
})->with([
    'Code 128' => ['code128', '12345', 220],
    'Code 128 with descenders' => ['code128', 'Agjp9', 220],
    'EAN-8' => ['ean', '9638507', 162],
    'EAN-13' => ['ean', '400638133393', 234],
]);

test('display barcode rotation preserves sharp source colors and transparent corners', function (): void {
    $painter = resolve(RasterPainter::class);
    $canvas = $painter->canvas(180, 100, false);
    $painter->shape($canvas, 'rectangle', '#FF0000', '#FF0000', 0, []);
    $barcode = resolve(ContentLayoutRenderer::class)->displayBarcode([
        'type' => 'barcode', 'x' => 90, 'y' => 50, 'width' => 140, 'height' => 40,
        'anchor' => 'center', 'rotation' => 17,
        'settings' => ['value' => 'A', 'show_text' => true],
    ], 180, 100, 180, 100);
    $canvas->insert($barcode, 0, 0);
    $colors = [];
    for ($y = 0; $y < 100; $y++) {
        for ($x = 0; $x < 180; $x++) {
            $colors[$canvas->rgb($x, $y)] = true;
        }
    }
    $colors = array_keys($colors);
    sort($colors);

    expect($colors)->toBe([0x000000, 0xFF0000, 0xFFFFFF]);
});

test('barcodes reject invalid values and formats', function (string $value, string $format, string $field): void {
    try {
        BarcodePattern::encode($value, $format);
        $this->fail('Invalid barcode input was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }
})->with([
    'EAN with invalid EAN-13 check digit' => ['4006381333932', 'ean', 'value'],
    'EAN with invalid EAN-8 check digit' => ['96385075', 'ean', 'value'],
    'EAN with non-digits' => ['40063813339a', 'ean', 'value'],
    'Code 128 with a control character' => ["bad\nvalue", 'code128', 'value'],
    'unsupported format' => ['12345', 'unknown', 'format'],
]);

test('barcodes that cannot fit in their element fail explicitly', function (): void {
    expect(fn () => resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'barcode',
        'width' => 20,
        'height' => 12,
        'settings' => ['value' => '12345', 'format' => 'code128'],
    ]], 20, 12))->toThrow(RuntimeException::class, 'The barcode does not fit within its element.');
});

test('EAN text sits below regular bars while guard bars extend into its gaps', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = [
        'type' => 'barcode',
        'width' => 234,
        'height' => 60,
        'style' => ['color' => '#1267AB'],
        'settings' => ['value' => '400638133393', 'format' => 'ean', 'show_text' => true],
    ];
    $withText = resolve(ImageManagerInterface::class)->decodeBinary($renderer->render([$element], 234, 60));
    $element['settings']['show_text'] = false;
    $withoutText = resolve(ImageManagerInterface::class)->decodeBinary($renderer->render([$element], 234, 60));
    $labelHasInk = false;
    $leadingDigitHasInk = false;
    $blackTextHasInk = false;
    $hiddenLeadingDigitHasInk = false;
    for ($y = 49; $y < 60; $y++) {
        for ($x = 0; $x < 234; $x++) {
            $color = $withText->colorAt($x, $y)->toHex();
            if ($color !== 'ffffff') {
                $labelHasInk = true;
                $leadingDigitHasInk = $leadingDigitHasInk || $x < 22;
            }
            $blackTextHasInk = $blackTextHasInk || $color === '000000';
            if ($x < 22) {
                $hiddenLeadingDigitHasInk = $hiddenLeadingDigitHasInk || $withoutText->colorAt($x, $y)->toHex() !== 'ffffff';
            }
        }
    }

    expect($withText->colorAt(34, 39)->toHex())->toBe('1267ab')
        ->and($withText->colorAt(34, 40)->toHex())->toBe('ffffff')
        ->and($withText->colorAt(22, 50)->toHex())->toBe('1267ab')
        ->and($withText->colorAt(114, 50)->toHex())->toBe('1267ab')
        ->and($withText->colorAt(206, 50)->toHex())->toBe('1267ab')
        ->and($withText->colorAt(22, 51)->toHex())->toBe('ffffff')
        ->and($withText->colorAt(114, 51)->toHex())->toBe('ffffff')
        ->and($withText->colorAt(206, 51)->toHex())->toBe('ffffff')
        ->and($labelHasInk)->toBeTrue()
        ->and($leadingDigitHasInk)->toBeTrue()
        ->and($blackTextHasInk)->toBeFalse()
        ->and($hiddenLeadingDigitHasInk)->toBeFalse();
});

test('EAN-8 digits render below the two bar groups', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'barcode',
        'width' => 162,
        'height' => 60,
        'style' => ['color' => '#1267AB'],
        'settings' => ['value' => '9638507', 'format' => 'ean', 'show_text' => true],
    ]], 162, 60));
    $labelHasInk = false;
    for ($y = 49; $y < 60; $y++) {
        for ($x = 0; $x < 162; $x++) {
            $labelHasInk = $labelHasInk || $image->colorAt($x, $y)->toHex() === '1267ab';
        }
    }

    expect($labelHasInk)->toBeTrue();
});

test('image display modes render and align the image inside its element', function (string $mode, string $horizontal, string $vertical, string $topLeft, string $bottomRight): void {
    Storage::fake('local');
    $painter = resolve(RasterPainter::class);
    $source = $painter->canvas(20, 10, true);
    $left = $painter->canvas(10, 10, true);
    $right = $painter->canvas(10, 10, true);
    $painter->shape($left, 'rectangle', '#FF0000', '#FF0000', 0, []);
    $painter->shape($right, 'rectangle', '#0000FF', '#0000FF', 0, []);
    $source->insert($left, 0, 0);
    $source->insert($right, 10, 0);
    $png = $source->png();
    $path = resolve(ContentImages::class)->store('test-content', $png);

    $output = resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'image', 'width' => 20, 'height' => 20,
        'settings' => ['asset' => $path, 'mode' => $mode],
        'style' => ['align' => $horizontal, 'vertical_align' => $vertical],
    ]], 20, 20, contentId: 'test-content');
    $image = resolve(ImageManagerInterface::class)->decodeBinary($output);

    expect($image->colorAt(1, 1)->toHex())->toBe($topLeft)
        ->and($image->colorAt(18, 18)->toHex())->toBe($bottomRight);
})->with([
    'fill' => ['fill', 'right', 'bottom', 'ff0000', '0000ff'],
    'contain top' => ['contain', 'left', 'top', 'ff0000', 'ffffff'],
    'contain bottom' => ['contain', 'right', 'bottom', 'ffffff', '0000ff'],
    'cover left' => ['cover', 'left', 'top', 'ff0000', 'ff0000'],
    'cover right' => ['cover', 'right', 'bottom', '0000ff', '0000ff'],
    'none bottom' => ['none', 'left', 'bottom', 'ffffff', '0000ff'],
    'contain centered' => ['contain', 'center', 'middle', 'ffffff', 'ffffff'],
]);

test('unreadable uploaded images produce a warning and an editor placeholder', function (?string $contentId, string $warning): void {
    Storage::fake('local');
    Log::spy();
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = ['type' => 'image', 'width' => 20, 'height' => 20, 'settings' => ['asset' => 'invalid.png']];

    $png = $renderer->render([$element], 20, 20, contentId: $contentId, showMissingImagePlaceholders: true);

    expect($renderer->hasMissingImages())->toBeTrue()
        ->and($renderer->imageWarnings())->toBe([$warning])
        ->and(resolve(ImageManagerInterface::class)->decodeBinary($png)->colorAt(5, 6)->toHex())->not->toBe('ffffff');
    Log::shouldHaveReceived('warning')->once();
})->with([
    'invalid path' => ['test-content', 'Invalid content image path.'],
    'missing context' => [null, 'The content image context is missing.'],
]);

test('invalid image source and display mode are rejected', function (): void {
    Storage::fake('local');
    $path = resolve(ContentImages::class)->store('test-content', resolve(RasterPainter::class)->canvas(4, 4, false)->png());
    $renderer = resolve(ContentLayoutRenderer::class);

    expect(fn () => $renderer->render([['type' => 'image', 'settings' => ['source_type' => 'unknown']]], 20, 20))
        ->toThrow(RuntimeException::class, 'Invalid image source.')
        ->and(fn () => $renderer->render([['type' => 'image', 'settings' => ['asset' => $path, 'mode' => 'unknown']]], 20, 20, contentId: 'test-content'))
        ->toThrow(RuntimeException::class, 'Invalid image display mode.');
});

test('none crops oversized images according to alignment without affecting other elements', function (): void {
    Storage::fake('local');
    $painter = resolve(RasterPainter::class);
    $source = $painter->canvas(20, 10, true);
    $left = $painter->canvas(10, 10, true);
    $right = $painter->canvas(10, 10, true);
    $painter->shape($left, 'rectangle', '#FF0000', '#FF0000', 0, []);
    $painter->shape($right, 'rectangle', '#0000FF', '#0000FF', 0, []);
    $source->insert($left, 0, 0);
    $source->insert($right, 10, 0);
    $path = resolve(ContentImages::class)->store('test-content', $source->png());

    $output = resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'image', 'x' => 5, 'y' => 0, 'width' => 10, 'height' => 20,
        'settings' => ['asset' => $path, 'mode' => 'none'],
        'style' => ['align' => 'right', 'vertical_align' => 'bottom'],
    ]], 20, 20, contentId: 'test-content');
    $image = resolve(ImageManagerInterface::class)->decodeBinary($output);

    expect($image->colorAt(6, 18)->toHex())->toBe('0000ff')
        ->and($image->colorAt(6, 1)->toHex())->toBe('ffffff')
        ->and($image->colorAt(4, 18)->toHex())->toBe('ffffff');
});

test('element bounds are solid black and two pixels wide only when requested', function (int $width, int $height): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $images = resolve(ImageManagerInterface::class);
    $elements = [
        ['type' => 'text', 'x' => 3, 'y' => 4, 'width' => $width, 'height' => $height, 'settings' => ['text' => '']],
        ['type' => 'text', 'x' => 20, 'y' => 4, 'width' => 5, 'height' => 5, 'enabled' => false],
    ];
    $plain = $images->decodeBinary($renderer->render($elements, 30, 20));
    $bordered = $images->decodeBinary($renderer->render($elements, 30, 20, showElementBounds: true));

    for ($y = 0; $y < 20; $y++) {
        for ($x = 0; $x < 30; $x++) {
            $inside = $x >= 3 && $x < 3 + $width && $y >= 4 && $y < 4 + $height;
            $border = $inside && ($x < 5 || $x >= 3 + $width - 2 || $y < 6 || $y >= 4 + $height - 2);

            expect($plain->colorAt($x, $y)->toHex())->toBe('ffffff')
                ->and($bordered->colorAt($x, $y)->toHex())->toBe($border ? '000000' : 'ffffff');
        }
    }
})->with([[12, 10], [1, 8], [8, 1], [2, 2]]);

test('editor bounds display red circumferences only for circular shapes', function (string $shape, bool $hasGuide): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = [
        'type' => 'shape', 'x' => 10, 'y' => 10, 'width' => 81, 'height' => 61,
        'settings' => ['shape' => $shape, 'stroke_color' => '#FFFFFF', 'fill_color' => '#FFFFFF'],
    ];
    $images = resolve(ImageManagerInterface::class);
    $preview = $images->decodeBinary($renderer->render([$element], 101, 81, showElementBounds: true));
    $output = $images->decodeBinary($renderer->render([$element], 101, 81));

    expect($preview->colorAt(50, 10)->toHex())->toBe($hasGuide ? 'ff0000' : '000000')
        ->and($preview->colorAt(50, 11)->toHex())->toBe($hasGuide ? 'ff0000' : '000000')
        ->and($preview->colorAt(10, 10)->toHex())->toBe('000000')
        ->and($output->colorAt(50, 10)->toHex())->toBe('ffffff');
})->with([
    ['circle', true], ['polygon', true], ['star', true], ['rectangle', false], ['line', false],
]);

test('star editor guide follows the configured inner radius and is absent from output', function (float $ratio, int $top): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = [
        'type' => 'shape', 'x' => 10, 'y' => 10, 'width' => 81, 'height' => 81,
        'settings' => ['shape' => 'star', 'stroke_color' => '#FFFFFF', 'fill_color' => '#FFFFFF', 'inner_radius_ratio' => $ratio],
    ];
    $images = resolve(ImageManagerInterface::class);
    $preview = $images->decodeBinary($renderer->render([$element], 101, 101, showElementBounds: true));
    $output = $images->decodeBinary($renderer->render([$element], 101, 101));

    expect($preview->colorAt(50, $top)->toHex())->toBe('00ff00')
        ->and($preview->colorAt(50, $top + 1)->toHex())->toBe('00ff00')
        ->and($preview->colorAt(50, 50)->toHex())->toBe('ffffff')
        ->and($output->colorAt(50, $top)->toHex())->toBe('ffffff');
})->with([[0.5, 29], [0.25, 39]]);

test('star guides account for the inset of wide strokes', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'x' => 10, 'y' => 10, 'width' => 101, 'height' => 101,
        'settings' => [
            'shape' => 'star', 'stroke_width' => 11, 'inner_radius_ratio' => 0.5,
            'fill_color' => '#FFFFFF', 'stroke_color' => '#FFFFFF',
        ],
    ]], 121, 121, showElementBounds: true));

    expect($image->colorAt(60, 14)->toHex())->toBe('ff0000')
        ->and($image->colorAt(60, 15)->toHex())->toBe('ff0000')
        ->and($image->colorAt(60, 37)->toHex())->toBe('00ff00')
        ->and($image->colorAt(60, 38)->toHex())->toBe('00ff00');
});

test('star inner guide remains centered for even and odd dimensions', function (int $size): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'width' => $size, 'height' => $size,
        'settings' => ['shape' => 'star', 'inner_radius_ratio' => 0.5, 'stroke_color' => '#FFFFFF', 'fill_color' => '#FFFFFF'],
    ]], $size, $size, showElementBounds: true));

    $center = intdiv($size, 2);
    for ($position = 0; $position < $size; $position++) {
        expect($image->colorAt($center, $position)->toHex())
            ->toBe($image->colorAt($center, $size - 1 - $position)->toHex());
    }
})->with([80, 81]);

test('shape guides rotate with the element and are omitted for disabled elements', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = [
        'type' => 'shape', 'x' => 50, 'y' => 50, 'width' => 61, 'height' => 41, 'anchor' => 'center', 'rotation' => 90,
        'settings' => ['shape' => 'star', 'stroke_color' => '#FFFFFF', 'fill_color' => '#FFFFFF', 'inner_radius_ratio' => 0.5],
    ];
    $images = resolve(ImageManagerInterface::class);
    $preview = $images->decodeBinary($renderer->render([$element], 101, 101, showElementBounds: true));
    $element['enabled'] = false;
    $disabled = $images->decodeBinary($renderer->render([$element], 101, 101, showElementBounds: true));

    expect($preview->colorAt(30, 50)->toHex())->toBe('ff0000')
        ->and($preview->colorAt(40, 50)->toHex())->toBe('00ff00')
        ->and($disabled->colorAt(30, 50)->toHex())->toBe('ffffff')
        ->and($disabled->colorAt(40, 50)->toHex())->toBe('ffffff');
});

test('GD previews preserve the reference pixels for rotated elements', function (string $shape, string $expectedHash): void {
    $element = [
        'type' => $shape === 'text' ? 'text' : 'shape',
        'width' => 37,
        'height' => 29,
        'x' => 30,
        'y' => 25,
        'rotation' => 27,
        'anchor' => 'center',
        'settings' => [
            'shape' => $shape,
            'fill_color' => '#FF0000',
            'stroke_color' => '#000000',
            'stroke_width' => 2,
            'text' => 'Hello',
        ],
        'style' => ['font_size' => 12, 'underline' => true],
    ];

    $png = resolve(ContentLayoutRenderer::class)->render([$element], 64, 50, 90, true);
    $image = resolve(ImageManagerInterface::class)->decodeBinary($png);
    expect($image->width())->toBe(50);
    expect($image->height())->toBe(64);

    $pixels = '';
    for ($y = 0; $y < 64; $y++) {
        for ($x = 0; $x < 50; $x++) {
            $pixels .= pack('N', (int) hexdec(substr($image->colorAt($x, $y)->toHex(), 0, 6)));
        }
    }

    expect(hash('sha256', $pixels))->toBe($expectedHash);
})->with([
    ['rectangle', '9da0c761e59bf0ae31b2633ba130576031004ffd156be21a791ab9d10547e449'],
    ['line', '4137d660323bf0d76f3561a5a671cf8b4cc0ea64be05224adcdacaa955d8ea8e'],
    ['circle', '08013f8046c446e0943d2a203254675cb000c85e806b7cc0fd1b90ec4e62148b'],
    ['polygon', '4f991399d3aed424afeab57bfff0c1f29d9026baecc665eb03ac37a83a7c7b35'],
    ['star', '6f39394c05bd64d69d2db0a2f947a325734005a44611396c956c858e1dafdb7d'],
    ['text', 'b51f8be3ac788b6a5dece7f82df110746c225b3f7d75cb2c8aed00dcbd90ce7e'],
]);

test('content previews use the bound raster painter', function (): void {
    $painter = new class(resolve(InterventionRasterPainter::class)) implements RasterPainter
    {
        public int $shapes = 0;

        public int $inspections = 0;

        public function __construct(private readonly RasterPainter $delegate) {}

        public function canvas(int $width, int $height, bool $transparent): RasterImage
        {
            return $this->delegate->canvas($width, $height, $transparent);
        }

        public function checkerboard(int $width, int $height, string $color): RasterImage
        {
            return $this->delegate->checkerboard($width, $height, $color);
        }

        public function readPng(string $path): RasterImage
        {
            return $this->delegate->readPng($path);
        }

        public function readBinary(string $bytes): RasterImage
        {
            return $this->delegate->readBinary($bytes);
        }

        public function inspectImage(string $bytes): array
        {
            $this->inspections++;

            return $this->delegate->inspectImage($bytes);
        }

        public function normalizeImage(string $bytes, int $width, int $height): string
        {
            return $this->delegate->normalizeImage($bytes, $width, $height);
        }

        public function icon(string $character, int $size, string $color): RasterImage
        {
            return $this->delegate->icon($character, $size, $color);
        }

        public function line(RasterImage $image, int $x1, int $y1, int $x2, int $y2, string $color, int $width = 1): void
        {
            $this->delegate->line($image, $x1, $y1, $x2, $y2, $color, $width);
        }

        public function shape(RasterImage $image, string $shape, string $fill, string $stroke, int $strokeWidth, array $points, array $options = []): void
        {
            $this->shapes++;
            $this->delegate->shape($image, $shape, $fill, $stroke, $strokeWidth, $points, $options);
        }

        public function text(RasterImage $image, string $text, int $x, int $baseline, string $fontPath, int $fontSize, string $color): void
        {
            $this->delegate->text($image, $text, $x, $baseline, $fontPath, $fontSize, $color);
        }

        public function bitmapText(string $text, string $color, int $font = 5, bool $transparent = false): RasterImage
        {
            return $this->delegate->bitmapText($text, $color, $font, $transparent);
        }

        public function textBounds(string $text, string $fontPath, int $fontSize): array
        {
            return $this->delegate->textBounds($text, $fontPath, $fontSize);
        }
    };
    app()->instance(RasterPainter::class, $painter);

    $png = resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape',
        'width' => 10,
        'height' => 10,
        'settings' => ['fill_color' => '#FF0000'],
    ]], 10, 10);
    $image = resolve(ImageManagerInterface::class)->decodeBinary($png);

    expect($painter->shapes)->toBe(1);
    expect($image->colorAt(5, 5)->toHex())->toBe('ff0000');
    resolve(ContentImages::class)->normalize($png, 10, 10);
    expect($painter->inspections)->toBe(1);
});

test('checkerboard raster covers small and odd-sized images', function (int $width, int $height): void {
    $image = resolve(RasterPainter::class)->checkerboard($width, $height, '#123456');

    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            expect($image->rgb($x, $y))->toBe(($x + $y) % 2 === 0 ? 0x123456 : 0xFFFFFF);
        }
    }
})->with([[1, 1], [1, 5], [5, 1], [2, 2], [2, 3], [3, 2], [5, 5]]);

test('checkerboard raster preserves its pattern across larger uneven dimensions', function (): void {
    $image = resolve(RasterPainter::class)->checkerboard(257, 513, '#123456');

    foreach ([[0, 0], [1, 0], [127, 128], [128, 128], [255, 511], [256, 512]] as [$x, $y]) {
        expect($image->rgb($x, $y))->toBe(($x + $y) % 2 === 0 ? 0x123456 : 0xFFFFFF);
    }
});

test('shapes render transparent, solid and linear gradient fills over existing content', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $images = resolve(ImageManagerInterface::class);
    $background = ['type' => 'shape', 'width' => 21, 'height' => 21, 'settings' => ['fill_color' => '#0000FF', 'stroke_color' => '#0000FF']];
    $shape = ['type' => 'shape', 'width' => 21, 'height' => 21, 'settings' => [
        'shape' => 'rectangle', 'fill_type' => 'none', 'fill_color' => '#FF0000', 'fill_color_2' => '#FFFFFF',
        'stroke_color' => '#000000', 'stroke_width' => 1,
    ]];

    $none = $images->decodeBinary($renderer->render([$background, $shape], 21, 21));
    expect($none->colorAt(10, 10)->toHex())->toBe('0000ff')
        ->and($none->colorAt(0, 0)->toHex())->toBe('000000');

    $shape['settings']['fill_type'] = 'solid';
    $solid = $images->decodeBinary($renderer->render([$background, $shape], 21, 21));
    expect($solid->colorAt(10, 10)->toHex())->toBe('ff0000');

    $shape['settings']['fill_type'] = 'gradient';
    $shape['settings']['gradient_angle'] = 0;
    $gradient = $images->decodeBinary($renderer->render([$background, $shape], 21, 21));
    expect($gradient->colorAt(2, 10)->toHex())->toBe('ff1a1a')
        ->and($gradient->colorAt(18, 10)->toHex())->toBe('ffe6e6')
        ->and($gradient->colorAt(0, 10)->toHex())->toBe('000000');
});

test('zero width shapes render their fill without a stroke', function (string $shape): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $images = resolve(ImageManagerInterface::class);
    $element = ['type' => 'shape', 'width' => 41, 'height' => 41, 'settings' => [
        'shape' => $shape, 'stroke_width' => 0, 'stroke_color' => '', 'fill_type' => 'solid', 'fill_color' => '#FF0000',
    ]];
    $solid = $images->decodeBinary($renderer->render([$element], 41, 41));
    $element['settings']['fill_type'] = 'none';
    $empty = $images->decodeBinary($renderer->render([$element], 41, 41));

    for ($y = 0; $y < 41; $y++) {
        for ($x = 0; $x < 41; $x++) {
            expect($solid->colorAt($x, $y)->toHex())->not->toBe('000000')
                ->and($empty->colorAt($x, $y)->toHex())->toBe('ffffff');
        }
    }
    expect($solid->colorAt(20, 20)->toHex())->toBe('ff0000')
        ->and($solid->colorAt(20, 0)->toHex())->toBe('ff0000');
})->with(['rectangle', 'circle', 'polygon', 'star']);

test('zero width unfilled shapes and lines preserve underlying content', function (string $shape): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $background = ['type' => 'shape', 'width' => 41, 'height' => 41, 'settings' => [
        'fill_color' => '#0000FF', 'stroke_color' => '#0000FF',
    ]];
    $invisible = ['type' => 'shape', 'width' => 41, 'height' => 41, 'settings' => [
        'shape' => $shape, 'stroke_width' => 0, 'fill_type' => 'none',
    ]];

    expect($renderer->render([$background, $invisible], 41, 41))
        ->toBe($renderer->render([$background], 41, 41));
})->with(['rectangle', 'circle', 'polygon', 'star', 'line']);

test('zero width line is invisible', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'width' => 21, 'height' => 21,
        'settings' => ['shape' => 'line', 'stroke_width' => 0],
    ]], 21, 21));

    for ($y = 0; $y < 21; $y++) {
        for ($x = 0; $x < 21; $x++) {
            expect($image->colorAt($x, $y)->toHex())->toBe('ffffff');
        }
    }
});

test('zero width shape can render gradient fills and editor guides', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'width' => 41, 'height' => 41,
        'settings' => [
            'shape' => 'star', 'stroke_width' => 0, 'fill_type' => 'gradient',
            'fill_color' => '#FF0000', 'fill_color_2' => '#FFFFFF',
        ],
    ]], 41, 41, showElementBounds: true));

    expect($image->colorAt(20, 0)->toHex())->toBe('ff0000')
        ->and($image->colorAt(20, 10)->toHex())->toBe('00ff00')
        ->and($image->colorAt(20, 20)->toHex())->toBe('ff8080');
});

test('radial gradients honor their center and circles honor stroke width', function (): void {
    $element = ['type' => 'shape', 'width' => 41, 'height' => 41, 'settings' => [
        'shape' => 'circle', 'fill_type' => 'gradient', 'fill_color' => '#FF0000',
        'fill_color_2' => '#FFFFFF', 'stroke_color' => '#000000', 'stroke_width' => 4,
        'gradient_type' => 'radial', 'gradient_center_x' => 25, 'gradient_center_y' => 50,
    ]];
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([$element], 41, 41));

    expect($image->colorAt(10, 20)->toHex())->toBe('ff0000')
        ->and($image->colorAt(30, 20)->toHex())->not->toBe('ff0000')
        ->and($image->colorAt(20, 1)->toHex())->toBe('000000')
        ->and($image->colorAt(20, 3)->toHex())->toBe('000000');
});

test('unfilled closed shapes preserve underlying pixels', function (string $shape): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([
        ['type' => 'shape', 'width' => 41, 'height' => 41, 'settings' => ['fill_color' => '#0000FF', 'stroke_color' => '#0000FF']],
        ['type' => 'shape', 'width' => 41, 'height' => 41, 'settings' => [
            'shape' => $shape, 'fill_type' => 'none', 'stroke_color' => '#FF0000', 'stroke_width' => 2,
        ]],
    ], 41, 41));

    expect($image->colorAt(20, 20)->toHex())->toBe('0000ff')
        ->and($image->colorAt(20, 0)->toHex())->toBe('ff0000');
})->with(['rectangle', 'circle', 'polygon', 'star']);

test('rectangle outlines have the requested width inside their bounds', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'width' => 21, 'height' => 21,
        'settings' => ['fill_type' => 'none', 'stroke_color' => '#000000', 'stroke_width' => 4],
    ]], 21, 21));

    expect($image->colorAt(3, 10)->toHex())->toBe('000000')
        ->and($image->colorAt(4, 10)->toHex())->toBe('ffffff')
        ->and($image->colorAt(17, 10)->toHex())->toBe('000000');
});

test('rectangle outlines have round joins and preserve the selected fill', function (string $fillType, string $center): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'width' => 41, 'height' => 41,
        'settings' => [
            'shape' => 'rectangle', 'fill_type' => $fillType,
            'stroke_color' => '#000000', 'stroke_width' => 4,
            'fill_color' => '#FF0000', 'fill_color_2' => '#FFFFFF',
        ],
    ]], 41, 41));

    expect($image->colorAt(0, 0)->toHex())->toBe('ffffff')
        ->and($image->colorAt(20, 0)->toHex())->toBe('000000')
        ->and($image->colorAt(20, 3)->toHex())->toBe('000000')
        ->and($image->colorAt(0, 4)->toHex())->toBe('000000')
        ->and($image->colorAt(20, 4)->toHex())->toBe(match ($fillType) {
            'none' => 'ffffff', 'solid' => 'ff0000', default => 'ff8080',
        })
        ->and($image->colorAt(0, 20)->toHex())->toBe('000000')
        ->and($image->colorAt(40, 20)->toHex())->toBe('000000')
        ->and($image->colorAt(20, 40)->toHex())->toBe('000000')
        ->and($image->colorAt(20, 20)->toHex())->toBe($center);
})->with([['none', 'ffffff'], ['solid', 'ff0000'], ['gradient', 'ff8080']]);

test('polygon and star strokes have round joins without filling their interiors', function (string $shape): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $images = resolve(ImageManagerInterface::class);
    $element = ['type' => 'shape', 'width' => 81, 'height' => 81, 'settings' => [
        'shape' => $shape, 'fill_type' => 'none', 'stroke_width' => 9,
    ]];
    $image = $images->decodeBinary($renderer->render([$element], 81, 81));

    expect($image->colorAt(40, 0)->toHex())->toBe('000000')
        ->and($image->colorAt(36, 0)->toHex())->toBe('ffffff')
        ->and($image->colorAt(37, 1)->toHex())->toBe('000000')
        ->and($image->colorAt(40, 40)->toHex())->toBe('ffffff');
})->with(['polygon', 'star']);

test('rounded unfilled shapes preserve the content beneath their corners and interiors', function (string $shape): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([
        ['type' => 'shape', 'width' => 41, 'height' => 41, 'settings' => ['fill_color' => '#0000FF', 'stroke_color' => '#0000FF']],
        ['type' => 'shape', 'width' => 41, 'height' => 41, 'settings' => [
            'shape' => $shape, 'fill_type' => 'none', 'stroke_color' => '#FF0000', 'stroke_width' => 6,
        ]],
    ], 41, 41));

    expect($image->colorAt(0, 0)->toHex())->toBe('0000ff')
        ->and($image->colorAt(20, 20)->toHex())->toBe('0000ff');
})->with(['rectangle', 'polygon', 'star']);

test('wide strokes are limited by the shape dimensions', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = ['type' => 'shape', 'width' => 41, 'height' => 21, 'settings' => [
        'shape' => 'rectangle', 'fill_type' => 'solid', 'stroke_width' => 100,
    ]];
    $image = resolve(ImageManagerInterface::class)->decodeBinary($renderer->render([$element], 41, 21));

    expect($image->colorAt(0, 0)->toHex())->toBe('ffffff')
        ->and($image->colorAt(20, 10)->toHex())->toBe('000000')
        ->and($image->colorAt(20, 0)->toHex())->toBe('000000');
});

test('obsolete corner radius settings do not affect shape rendering', function (string $shape): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = ['type' => 'shape', 'width' => 41, 'height' => 41, 'settings' => [
        'shape' => $shape, 'fill_type' => 'gradient', 'stroke_width' => 3,
    ]];
    $legacy = $renderer->render([$element], 41, 41);
    $element['settings']['corner_radius'] = 20;

    expect($renderer->render([$element], 41, 41))->toBe($legacy);
})->with(['rectangle', 'polygon', 'star']);

test('small rounded shapes with wide outlines remain renderable', function (string $shape): void {
    $png = resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'width' => 2, 'height' => 2,
        'settings' => ['shape' => $shape, 'fill_type' => 'none', 'stroke_width' => 100],
    ]], 2, 2);

    expect($png)->toStartWith("\x89PNG\r\n\x1a\n");
})->with(['rectangle', 'polygon', 'star']);

test('circle outlines retain their width at all four bounds', function (int $size): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'width' => $size, 'height' => $size,
        'settings' => ['shape' => 'circle', 'fill_type' => 'none', 'stroke_width' => 4],
    ]], $size, $size));

    $center = intdiv($size, 2);
    for ($offset = 0; $offset < 4; $offset++) {
        expect($image->colorAt($center, $offset)->toHex())->toBe('000000')
            ->and($image->colorAt($center, $size - 1 - $offset)->toHex())->toBe('000000')
            ->and($image->colorAt($offset, $center)->toHex())->toBe('000000')
            ->and($image->colorAt($size - 1 - $offset, $center)->toHex())->toBe('000000');
    }
})->with([20, 21]);

test('line shapes have round caps at both element edges', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'width' => 41, 'height' => 9,
        'settings' => ['shape' => 'line', 'fill_type' => 'none', 'stroke_width' => 5],
    ]], 41, 9));

    expect($image->colorAt(0, 2)->toHex())->toBe('000000')
        ->and($image->colorAt(0, 0)->toHex())->toBe('ffffff')
        ->and($image->colorAt(2, 0)->toHex())->toBe('000000')
        ->and($image->colorAt(40, 6)->toHex())->toBe('000000')
        ->and($image->colorAt(40, 8)->toHex())->toBe('ffffff')
        ->and($image->colorAt(38, 8)->toHex())->toBe('000000');
});

test('even-width line caps fit inside both element edges', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'width' => 41, 'height' => 9,
        'settings' => ['shape' => 'line', 'stroke_width' => 4],
    ]], 41, 9));

    expect($image->colorAt(0, 1)->toHex())->toBe('000000')
        ->and($image->colorAt(0, 2)->toHex())->toBe('000000')
        ->and($image->colorAt(0, 0)->toHex())->toBe('ffffff')
        ->and($image->colorAt(40, 6)->toHex())->toBe('000000')
        ->and($image->colorAt(40, 7)->toHex())->toBe('000000')
        ->and($image->colorAt(40, 8)->toHex())->toBe('ffffff');
});

test('the join radius grows with the stroke width', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $images = resolve(ImageManagerInterface::class);
    $element = ['type' => 'shape', 'width' => 41, 'height' => 41, 'settings' => [
        'shape' => 'rectangle', 'fill_type' => 'none', 'stroke_width' => 4,
    ]];
    $narrow = $images->decodeBinary($renderer->render([$element], 41, 41));
    $element['settings']['stroke_width'] = 8;
    $wide = $images->decodeBinary($renderer->render([$element], 41, 41));

    expect($narrow->colorAt(0, 1)->toHex())->toBe('000000')
        ->and($wide->colorAt(0, 1)->toHex())->toBe('ffffff')
        ->and($wide->colorAt(0, 4)->toHex())->toBe('000000');
});

test('diagonal strokes have the requested perpendicular width and round caps', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'width' => 41, 'height' => 41,
        'settings' => ['shape' => 'line', 'stroke_width' => 5],
    ]], 41, 41));

    expect($image->colorAt(0, 0)->toHex())->toBe('ffffff')
        ->and($image->colorAt(0, 2)->toHex())->toBe('000000')
        ->and($image->colorAt(20, 17)->toHex())->toBe('000000')
        ->and($image->colorAt(20, 16)->toHex())->toBe('ffffff')
        ->and($image->colorAt(20, 23)->toHex())->toBe('000000')
        ->and($image->colorAt(20, 24)->toHex())->toBe('ffffff')
        ->and($image->colorAt(40, 38)->toHex())->toBe('000000')
        ->and($image->colorAt(40, 40)->toHex())->toBe('ffffff');
});

test('linear gradient direction is measured in element coordinates', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'shape', 'width' => 21, 'height' => 21,
        'settings' => [
            'shape' => 'rectangle', 'fill_type' => 'gradient', 'fill_color' => '#000000',
            'fill_color_2' => '#FFFFFF', 'gradient_type' => 'linear', 'gradient_angle' => 90,
        ],
    ]], 21, 21));

    expect($image->colorAt(10, 2)->toHex())->toBe('1a1a1a')
        ->and($image->colorAt(10, 18)->toHex())->toBe('e6e6e6');
});

test('polygon corners and star inner radius change their rendered geometry', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = ['type' => 'shape', 'width' => 51, 'height' => 51, 'settings' => [
        'shape' => 'polygon', 'fill_type' => 'solid', 'corners' => 3,
    ]];
    $triangle = $renderer->render([$element], 51, 51);
    $element['settings']['corners'] = 6;
    expect($renderer->render([$element], 51, 51))->not->toBe($triangle);

    $element['settings']['shape'] = 'star';
    $element['settings']['inner_radius_ratio'] = 0.2;
    $narrow = $renderer->render([$element], 51, 51);
    $element['settings']['inner_radius_ratio'] = 0.8;
    expect($renderer->render([$element], 51, 51))->not->toBe($narrow);
});

test('content previews render wrapped and domain-specific text elements', function (): void {
    $elements = [
        ['type' => 'text', 'settings' => ['text' => '']],
        [
            'type' => 'text',
            'width' => 16,
            'height' => 12,
            'settings' => ['text' => "\n"],
            'style' => ['wrap' => false, 'align' => 'right', 'vertical_align' => 'bottom'],
        ],
        [
            'type' => 'text',
            'width' => 16,
            'height' => 12,
            'settings' => ['text' => " \n "],
        ],
        [
            'type' => 'text',
            'width' => 2,
            'height' => 24,
            'settings' => ['text' => 'longword next'],
            'style' => ['wrap' => true, 'max_lines' => 2, 'font_size' => 8, 'character_spacing' => 0.5],
        ],
        ['type' => 'datetime', 'width' => 60, 'height' => 12, 'settings' => ['prefix' => 'Today', 'format' => 'date']],
        ['type' => 'news', 'width' => 60, 'height' => 12, 'settings' => ['source' => 'Headlines']],
        ['type' => 'weather', 'width' => 60, 'height' => 12, 'settings' => ['location' => 'Vienna']],
        ['type' => 'calendar', 'width' => 60, 'height' => 12, 'settings' => ['source' => 'Events']],
        ['type' => 'image', 'width' => 60, 'height' => 12],
        ['type' => 'icon', 'width' => 60, 'height' => 12, 'settings' => ['icon' => 'sun']],
        ['type' => 'qr', 'width' => 60, 'height' => 60, 'settings' => ['value' => 'https://example.test']],
        ['type' => 'barcode', 'width' => 120, 'height' => 12, 'settings' => ['value' => '12345']],
        ['type' => 'chart', 'width' => 60, 'height' => 12, 'settings' => ['chart_type' => 'line']],
        ['type' => 'custom', 'width' => 60, 'height' => 12],
        ['type' => 'text', 'enabled' => false, 'settings' => ['text' => 'disabled']],
    ];

    $png = resolve(ContentLayoutRenderer::class)->render($elements, 80, 60, showElementBounds: true);

    expect($png)->toStartWith("\x89PNG\r\n\x1a\n");
});

test('Lucide icons render at the requested size color and alignment', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $images = resolve(ImageManagerInterface::class);
    $element = [
        'type' => 'icon',
        'width' => 64,
        'height' => 64,
        'settings' => ['icon' => 'minus'],
        'style' => ['font_size' => 24, 'color' => '#FF0000', 'align' => 'left', 'vertical_align' => 'top'],
    ];

    $topLeft = $images->decodeBinary($renderer->render([$element], 64, 64));
    $element['style']['align'] = 'right';
    $element['style']['vertical_align'] = 'bottom';
    $bottomRight = $images->decodeBinary($renderer->render([$element], 64, 64));

    $redPixels = 0;
    for ($y = 0; $y < 64; $y++) {
        for ($x = 0; $x < 64; $x++) {
            $color = $topLeft->colorAt($x, $y)->toHex();
            if ($color !== 'ffffff') {
                expect($color)->toStartWith('ff');
                expect($x)->toBeLessThan(24);
                expect($y)->toBeLessThan(24);
                expect($bottomRight->colorAt($x + 40, $y + 40)->toHex())->toBe($color);
                $redPixels++;
            }
        }
    }

    expect($redPixels)->toBeGreaterThan(0);
    expect($bottomRight->colorAt(12, 12)->toHex())->toBe('ffffff');
});

test('Lucide icons are clipped to element bounds and reject unknown names', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = [
        'type' => 'icon',
        'width' => 12,
        'height' => 12,
        'x' => 10,
        'y' => 10,
        'settings' => ['icon' => 'plus'],
        'style' => ['font_size' => 24, 'align' => 'center', 'vertical_align' => 'middle'],
    ];

    $image = resolve(ImageManagerInterface::class)->decodeBinary($renderer->render([$element], 32, 32));
    expect($image->colorAt(16, 16)->toHex())->toBe('000000');
    for ($y = 0; $y < 32; $y++) {
        for ($x = 0; $x < 32; $x++) {
            if ($x < 10 || $x >= 22 || $y < 10 || $y >= 22) {
                expect($image->colorAt($x, $y)->toHex())->toBe('ffffff');
            }
        }
    }

    $element['settings']['icon'] = '../invalid';
    expect(fn () => $renderer->render([$element], 32, 32))
        ->toThrow(RuntimeException::class, 'Unknown Lucide icon');
});

test('Lucide icon size and middle alignment control its visible extent', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'icon',
        'width' => 64,
        'height' => 64,
        'settings' => ['icon' => 'plus'],
        'style' => ['font_size' => 48, 'align' => 'center', 'vertical_align' => 'middle'],
    ]], 64, 64));

    expect($image->colorAt(32, 18)->toHex())->toBe('000000')
        ->and($image->colorAt(18, 32)->toHex())->toBe('000000')
        ->and($image->colorAt(32, 8)->toHex())->toBe('ffffff');
});

test('Lucide curved strokes have smooth edges that blend with underlying elements', function (): void {
    $image = resolve(ImageManagerInterface::class)->decodeBinary(resolve(ContentLayoutRenderer::class)->render([
        [
            'type' => 'shape',
            'width' => 96,
            'height' => 96,
            'settings' => ['fill_color' => '#0000FF', 'stroke_color' => '#0000FF'],
        ],
        [
            'type' => 'icon',
            'width' => 96,
            'height' => 96,
            'settings' => ['icon' => 'circle'],
            'style' => ['font_size' => 96, 'color' => '#FF0000'],
        ],
    ], 96, 96));

    $edgePixels = 0;
    for ($y = 0; $y < 96; $y++) {
        for ($x = 0; $x < 96; $x++) {
            $rgb = $image->colorAt($x, $y)->toHex();
            $red = hexdec(substr($rgb, 0, 2));
            $green = hexdec(substr($rgb, 2, 2));
            $blue = hexdec(substr($rgb, 4, 2));
            if ($red > 0 && $red < 255 && $blue > 0 && $blue < 255) {
                expect($green)->toBe(0);
                $edgePixels++;
            }
        }
    }

    expect($edgePixels)->toBeGreaterThan(100);
    expect($image->colorAt(48, 48)->toHex())->toBe('0000ff');
    expect($image->colorAt(48, 6)->toHex())->toBe('ff0000');
});

test('Lucide icons render from built assets when node modules are not deployed', function (): void {
    $basePath = base_path();
    $temporaryBase = sys_get_temp_dir().'/lucide-'.Str::uuid();
    $fontDirectory = $temporaryBase.'/resources/fonts/lucide-generated';
    File::ensureDirectoryExists($fontDirectory);
    File::copy($basePath.'/node_modules/lucide-static/font/lucide.ttf', $fontDirectory.'/lucide.ttf');
    File::copy($basePath.'/node_modules/lucide-static/font/codepoints.json', $fontDirectory.'/codepoints.json');

    try {
        expect(LucideFont::path())->toBe($basePath.'/node_modules/lucide-static/font/lucide.ttf');
        app()->setBasePath($temporaryBase);

        $png = resolve(ContentLayoutRenderer::class)->render([[
            'type' => 'icon',
            'width' => 24,
            'height' => 24,
            'settings' => ['icon' => 'sun'],
        ]], 24, 24);

        expect(LucideFont::path())->toBe($fontDirectory.'/lucide.ttf');
        expect(resolve(ImageManagerInterface::class)->decodeBinary($png)->colorAt(12, 8)->toHex())->not->toBe('ffffff');
    } finally {
        app()->setBasePath($basePath);
        File::deleteDirectory($temporaryBase);
    }
});

test('legacy home icons render as house icons', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $home = ['type' => 'icon', 'settings' => ['icon' => 'home']];
    $house = ['type' => 'icon', 'settings' => ['icon' => 'house']];

    expect($renderer->render([$home], 100, 50))->toBe($renderer->render([$house], 100, 50));
});

test('Lucide icons render at small sizes and with curved paths', function (string $name, int $size): void {
    $png = resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'icon',
        'width' => 64,
        'height' => 64,
        'settings' => ['icon' => $name],
        'style' => ['font_size' => $size],
    ]], 64, 64);

    expect($png)->toStartWith("\x89PNG\r\n\x1a\n");
    if ($size >= 24) {
        $image = resolve(ImageManagerInterface::class)->decodeBinary($png);
        $painted = 0;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($image->colorAt($x, $y)->toHex() !== 'ffffff') {
                    $painted++;
                }
            }
        }
        expect($painted)->toBeGreaterThan(0);
    }
})->with([
    ['sun', 1],
    ['sun', 2],
    ['heart', 48],
    ['loader-circle', 24],
]);
