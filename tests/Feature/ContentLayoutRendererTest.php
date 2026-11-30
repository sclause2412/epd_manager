<?php

declare(strict_types=1);

use App\Services\Epd2\ContentLayoutRenderer;
use App\Services\Epd2\InterventionRasterPainter;
use App\Services\Epd2\RasterImage;
use App\Services\Epd2\RasterPainter;
use Intervention\Image\Interfaces\ImageManagerInterface;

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
    ['rectangle', '9b68e7e8d8ba7966cf6551dd454896355e38889ac5749856368d21ad1bdaa0d5'],
    ['line', '20e07b8e45463136444d55f4789a86cc1becc8b4bdb6df8b256f2c262effb4ff'],
    ['circle', '53523bf7436a63e9a62eb049d68be2a3dd46d32bbd23f2ca7a7f13048bc6a812'],
    ['polygon', '5feff78beb3d470e16c872099fd2a4f6f74447efc1411af8eab891c2028ae078'],
    ['star', '325c1a6d966a99e46f7bb02b22a82d9ff98bb6ed33b42662cbc8446560e2b9fb'],
    ['text', '8a00baf99750097868e99b023fa265cde86c3b99f03326a711f16e57b119af63'],
]);

test('content previews use the bound raster painter', function (): void {
    $painter = new class(resolve(InterventionRasterPainter::class)) implements RasterPainter
    {
        public int $shapes = 0;

        public function __construct(private readonly RasterPainter $delegate) {}

        public function canvas(int $width, int $height, bool $transparent): RasterImage
        {
            return $this->delegate->canvas($width, $height, $transparent);
        }

        public function readPng(string $path): RasterImage
        {
            return $this->delegate->readPng($path);
        }

        public function line(RasterImage $image, int $x1, int $y1, int $x2, int $y2, string $color, int $width = 1): void
        {
            $this->delegate->line($image, $x1, $y1, $x2, $y2, $color, $width);
        }

        public function shape(RasterImage $image, string $shape, string $fill, string $stroke, int $strokeWidth, array $points): void
        {
            $this->shapes++;
            $this->delegate->shape($image, $shape, $fill, $stroke, $strokeWidth, $points);
        }

        public function text(RasterImage $image, string $text, int $x, int $baseline, string $fontPath, int $fontSize, string $color): void
        {
            $this->delegate->text($image, $text, $x, $baseline, $fontPath, $fontSize, $color);
        }

        public function bitmapText(string $text, string $color): RasterImage
        {
            return $this->delegate->bitmapText($text, $color);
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
        ['type' => 'qr', 'width' => 60, 'height' => 12, 'settings' => ['value' => 'https://example.test']],
        ['type' => 'barcode', 'width' => 60, 'height' => 12, 'settings' => ['value' => '12345']],
        ['type' => 'chart', 'width' => 60, 'height' => 12, 'settings' => ['chart_type' => 'line']],
        ['type' => 'custom', 'width' => 60, 'height' => 12],
        ['type' => 'text', 'enabled' => false, 'settings' => ['text' => 'disabled']],
    ];

    $png = resolve(ContentLayoutRenderer::class)->render($elements, 80, 60, showElementBounds: true);

    expect($png)->toStartWith("\x89PNG\r\n\x1a\n");
});
