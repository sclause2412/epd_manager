<?php

declare(strict_types=1);

use App\Services\Epd2\ContentLayoutRenderer;
use App\Services\Epd2\InterventionRasterPainter;
use App\Services\Epd2\LucideFont;
use App\Services\Epd2\RasterImage;
use App\Services\Epd2\RasterPainter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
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

        public function icon(string $character, int $size, string $color): RasterImage
        {
            return $this->delegate->icon($character, $size, $color);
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
