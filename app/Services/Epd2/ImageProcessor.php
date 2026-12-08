<?php

declare(strict_types=1);

namespace App\Services\Epd2;

use App\Services\Rendering\Raster\RasterPainter;
use App\Support\LogicalColors;
use RuntimeException;

final class ImageProcessor
{
    private const HEADER_SIZE = 5;

    public function __construct(
        private readonly RasterPainter $painter,
        private readonly Epd2Encoder $encoder,
    ) {}

    public static function planeSize(int $width, int $height): int
    {
        return intdiv(($width * $height) + 7, 8);
    }

    public static function totalSize(int $width, int $height, int $colorCount): int
    {
        return self::HEADER_SIZE + (self::planeSize($width, $height) * $colorCount);
    }

    /**
     * @param  array<int, string>  $colors
     */
    public function process(string $pngPath, int $width, int $height, array $colors): string
    {
        throw_if($width < 1 || $height < 1 || $width > 65535 || $height > 65535, RuntimeException::class, 'Invalid EPD2 dimensions.');

        throw_if(count($colors) < 1 || count($colors) > 255, RuntimeException::class, 'Invalid EPD2 color count.');

        $image = $this->painter->readPng($pngPath);
        throw_if($image->width() !== $width || $image->height() !== $height, RuntimeException::class, 'Generated PNG has the wrong dimensions.');

        throw_if(count(array_unique($colors)) !== count($colors), RuntimeException::class, 'Duplicate EPD2 colors are not supported.');
        $colorPlanes = array_flip(array_values($colors));
        $palette = $this->palette();

        $binary = $this->encoder->encode($image, count($colors), function (int $rgb) use ($palette, $colorPlanes): ?int {
            $matchedColor = $this->nearestColor(($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF, $palette);

            return $matchedColor === 'white' ? null : ($colorPlanes[$matchedColor] ?? null);
        });

        throw_if(strlen($binary) !== self::totalSize($width, $height, count($colors)), RuntimeException::class, 'Generated EPD file has an invalid size.');

        $values = unpack('nwidth/nheight/Ccount', substr($binary, 0, 5));
        throw_if($values === false
            || $values['width'] !== $width
            || $values['height'] !== $height
            || $values['count'] !== count($colors), RuntimeException::class, 'Generated EPD file has an invalid header.');

        return $binary;
    }

    /**
     * @return array<string, array{int, int, int}>
     */
    private function palette(): array
    {
        $palette = [];
        foreach (['white', 'black', 'red', 'yellow'] as $name) {
            $palette[$name] = LogicalColors::toRgb($name);
        }

        return $palette;
    }

    /**
     * @param  array<string, array{int, int, int}>  $palette
     */
    private function nearestColor(int $red, int $green, int $blue, array $palette): string
    {
        $best = 'white';
        $bestDistance = PHP_INT_MAX;

        foreach ($palette as $name => [$paletteRed, $paletteGreen, $paletteBlue]) {
            $distance = (($red - $paletteRed) ** 2)
                + (($green - $paletteGreen) ** 2)
                + (($blue - $paletteBlue) ** 2);

            if ($distance < $bestDistance) {
                $best = $name;
                $bestDistance = $distance;
            }
        }

        return $best;
    }
}
