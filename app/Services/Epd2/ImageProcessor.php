<?php

declare(strict_types=1);

namespace App\Services\Epd2;

use App\Support\LogicalColors;
use RuntimeException;

final class ImageProcessor
{
    private const HEADER_SIZE = 5;

    public function __construct(private readonly RasterPainter $painter) {}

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

        $planeSize = self::planeSize($width, $height);
        $planes = [];
        foreach ($colors as $color) {
            $planes[$color] = str_repeat("\0", $planeSize);
        }
        $palette = $this->palette();

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = $image->rgb($x, $y);
                $red = ($rgb >> 16) & 0xFF;
                $green = ($rgb >> 8) & 0xFF;
                $blue = $rgb & 0xFF;
                $matchedColor = $this->nearestColor($red, $green, $blue, $palette);

                if ($matchedColor === 'white' || ! isset($planes[$matchedColor])) {
                    continue;
                }

                $pixelIndex = ($y * $width) + $x;
                $byte = intdiv($pixelIndex, 8);
                $bit = 1 << ($pixelIndex % 8);
                $planes[$matchedColor][$byte] = chr(ord($planes[$matchedColor][$byte]) | $bit);
            }
        }

        $header = pack('nnC', $width, $height, count($colors));
        $binary = $header.implode('', array_map(
            static fn (string $color): string => $planes[$color],
            $colors,
        ));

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
