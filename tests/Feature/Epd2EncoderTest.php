<?php

declare(strict_types=1);

use App\Services\Epd2\Epd2Encoder;
use App\Services\Rendering\Raster\RasterImage;
use App\Services\Rendering\Raster\RasterPainter;

function epd2RasterImage(int $width, int $height): RasterImage
{
    return new class($width, $height) implements RasterImage
    {
        public function __construct(private readonly int $width, private readonly int $height) {}

        public function width(): int
        {
            return $this->width;
        }

        public function height(): int
        {
            return $this->height;
        }

        public function rotate(float $angle, string $background): void {}

        public function rotateNearest(float $angle, string $background): void {}

        public function insert(RasterImage $image, int $x, int $y): void {}

        public function rgb(int $x, int $y): int
        {
            return 0;
        }

        public function opacity(int $x, int $y): float
        {
            return 1.0;
        }

        public function resizeNearest(int $width, int $height): void {}

        public function resize(int $width, int $height): void {}

        public function crop(int $width, int $height, int $x, int $y): void {}

        public function png(): string
        {
            return '';
        }
    };
}

test('EPD2 preserves plane order and encodes rotated pixels', function (int $rotation, string $expected): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(3, 2, false);
    $painter->line($image, 0, 0, 0, 0, 'black');
    $painter->line($image, 1, 0, 1, 0, 'red');
    $painter->line($image, 0, 1, 0, 1, 'yellow');
    $painter->line($image, 1, 1, 1, 1, 'black');
    $painter->line($image, 2, 1, 2, 1, 'red');
    $planes = [0x000000 => 0, 0xFF0000 => 1, 0xFFFF00 => 2];

    $binary = resolve(Epd2Encoder::class)->encode($image, 3, fn (int $rgb): ?int => $planes[$rgb] ?? null, $rotation);

    expect($binary)->toBe($expected);
})->with([
    '0 degrees' => [0, "\x00\x03\x00\x02\x03\x11\x22\x08"],
    '90 degrees' => [90, "\x00\x02\x00\x03\x03\x18\x06\x20"],
    '180 degrees' => [180, "\x00\x03\x00\x02\x03\x22\x11\x04"],
    '270 degrees' => [270, "\x00\x02\x00\x03\x03\x06\x18\x01"],
]);

test('EPD2 V1 encodes the rotated raster and maps its color planes', function (): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(3, 2, false);
    $painter->line($image, 0, 0, 0, 0, 'black');

    $binary = resolve(Epd2Encoder::class)->encodeV1($image, 1, fn (int $rgb): ?int => $rgb === 0 ? 0 : null, 90);

    expect($binary)->toBe("\x00\x02\x00\x03\x01\x10");
});

test('EPD2 rejects pixels assigned to an invalid plane', function (): void {
    $image = resolve(RasterPainter::class)->canvas(1, 1, false);

    expect(fn (): string => resolve(Epd2Encoder::class)->encode($image, 1, fn (): int => 1))
        ->toThrow(RuntimeException::class, 'Invalid EPD2 color plane.');
});

test('EPD2 rejects outputs exceeding the size limit before reading pixels', function (): void {
    $image = Mockery::mock(RasterImage::class);
    $image->shouldReceive('width')->once()->andReturn(4000);
    $image->shouldReceive('height')->once()->andReturn(4000);

    expect(fn (): string => resolve(Epd2Encoder::class)->encode($image, 27, fn (): ?int => null))
        ->toThrow(RuntimeException::class, 'The EPD2 output exceeds the 50 MB limit.');
});

test('EPD2 V2 encodes the complete file example', function (): void {
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(8, 2, false);
    for ($x = 0; $x < 8; $x++) {
        $painter->line($image, $x, 0, $x, 0, 'red');
    }

    $binary = resolve(Epd2Encoder::class)->encodeV2(
        $image,
        2,
        fn (int $rgb, int $x, int $y): ?int => $y === 0 ? 0 : null,
    );

    expect($binary)->toBe(
        "EPD2\x02\x00\x08\x00\x02\x02"
        ."\x00\x00\x00\x03\x02\xFF\x00"
        ."\x00\x00\x00\x01\xC2",
    );
});

test('EPD2 V2 encodes repeated templates with copy blocks', function (): void {
    $image = epd2RasterImage(32, 1);
    $bytes = [0xA5, 0x5A];

    $binary = resolve(Epd2Encoder::class)->encodeV2(
        $image,
        1,
        fn (int $rgb, int $x): ?int => ($bytes[intdiv($x, 8) % 2] & (1 << ($x % 8))) !== 0 ? 0 : null,
    );

    expect($binary)->toBe("EPD2\x02\x00\x20\x00\x01\x01\x00\x00\x00\x04\x82\x02\xA5\x5A");
});

test('EPD2 V2 maps pixels at right-angle rotations', function (int $rotation, string $expected): void {
    $image = epd2RasterImage(3, 2);

    $binary = resolve(Epd2Encoder::class)->encodeV2(
        $image,
        1,
        fn (int $rgb, int $x, int $y): ?int => $x === 0 && $y === 0 ? 0 : null,
        $rotation,
    );

    expect($binary)->toBe($expected);
})->with([
    '90 degrees' => [90, "EPD2\x02\x00\x02\x00\x03\x01\x00\x00\x00\x02\x01\x10"],
    '180 degrees' => [180, "EPD2\x02\x00\x03\x00\x02\x01\x00\x00\x00\x02\x01\x20"],
]);

test('EPD2 V2 ends a literal before a following repeated byte run', function (): void {
    $image = epd2RasterImage(32, 1);
    $bytes = [0x01, 0x02, 0x02, 0x03];

    $binary = resolve(Epd2Encoder::class)->encodeV2(
        $image,
        1,
        fn (int $rgb, int $x): ?int => ($bytes[intdiv($x, 8)] & (1 << ($x % 8))) !== 0 ? 0 : null,
    );

    expect($binary)->toBe("EPD2\x02\x00\x20\x00\x01\x01\x00\x00\x00\x06\x01\x01\x42\x02\x01\x03");
});

test('EPD2 V2 encodes literal blocks when they are smaller than compressed blocks', function (): void {
    $image = epd2RasterImage(32, 1);
    $bytes = [0x01, 0x02, 0x04, 0x08];

    $binary = resolve(Epd2Encoder::class)->encodeV2(
        $image,
        1,
        fn (int $rgb, int $x): ?int => ($bytes[intdiv($x, 8)] & (1 << ($x % 8))) !== 0 ? 0 : null,
    );

    expect($binary)->toBe("EPD2\x02\x00\x20\x00\x01\x01\x00\x00\x00\x05\x04\x01\x02\x04\x08");
});

test('EPD2 V2 encodes extended zero run lengths', function (int $width, string $encodedLength): void {
    $image = epd2RasterImage($width, 1);
    $payload = "\xE0".$encodedLength;

    $binary = resolve(Epd2Encoder::class)->encodeV2($image, 1, fn (): ?int => null);

    expect($binary)->toBe("EPD2\x02".pack('nnC', $width, 1, 1).pack('N', strlen($payload)).$payload);
})->with([
    'one continuation byte' => [256, "\x20"],
    'two continuation bytes' => [32768, "\xA0\x00"],
]);

test('EPD2 V2 encodes extended repeated byte runs', function (): void {
    $image = epd2RasterImage(256, 1);
    $payload = "\x60\x20\xFF";

    $binary = resolve(Epd2Encoder::class)->encodeV2($image, 1, fn (): int => 0);

    expect($binary)->toBe("EPD2\x02\x01\x00\x00\x01\x01\x00\x00\x00\x03".$payload);
});

test('EPD2 rejects lengths outside the variable-length encoding range', function (): void {
    $method = new ReflectionMethod(Epd2Encoder::class, 'encodeLengthBytes');

    expect(fn () => $method->invoke(resolve(Epd2Encoder::class), PHP_INT_MAX))
        ->toThrow(RuntimeException::class, 'EPD2 length exceeds the supported encoding range.');
});
