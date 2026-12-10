<?php

declare(strict_types=1);

namespace App\Services\Rendering\Colors;

use App\Support\LogicalColors;
use InvalidArgumentException;

final class DisplayPalette
{
    private const BAYER = [
        [0, 8, 2, 10],
        [12, 4, 14, 6],
        [3, 11, 1, 9],
        [15, 7, 13, 5],
    ];

    /** @var list<array{float, float, float}> */
    private array $colors;

    /** @var list<int> */
    private array $rgbColors;

    /** @var array<int, array{int, float, int, float}> */
    private array $matches = [];

    /** @param list<string> $colors */
    public function __construct(array $colors)
    {
        throw_if($colors === [], InvalidArgumentException::class, 'A display palette must contain a background color.');
        $this->rgbColors = array_map(
            fn (string $color): int => (int) hexdec(substr(LogicalColors::toHex($color), 1)),
            $colors,
        );
        $this->colors = array_map(PerceptualColor::lab(...), $this->rgbColors);
    }

    public function nearest(int $rgb): int
    {
        return $this->closest($rgb)[0];
    }

    public function ordered(int $rgb, int $x, int $y): int
    {
        throw_if($x < 0 || $y < 0, InvalidArgumentException::class, 'Display pixel coordinates must be non-negative.');

        return $this->threshold($rgb, (self::BAYER[$y % 4][$x % 4] + 0.5) / 16);
    }

    public function threshold(int $rgb, float $threshold): int
    {
        throw_if($threshold < 0 || $threshold > 1, InvalidArgumentException::class, 'Invalid dithering threshold.');
        [$first, $firstDistance, $second, $secondDistance] = $this->closest($rgb);
        if ($firstDistance === 0.0 || $first === $second) {
            return $first;
        }

        return $threshold < $firstDistance / ($firstDistance + $secondDistance) ? $second : $first;
    }

    public function rgb(int $index): int
    {
        throw_unless(isset($this->rgbColors[$index]), InvalidArgumentException::class, 'Invalid display palette index.');

        return $this->rgbColors[$index];
    }

    public function contains(int $rgb): bool
    {
        return in_array($rgb, $this->rgbColors, true);
    }

    /** @return array{int, float, int, float} */
    private function closest(int $rgb): array
    {
        throw_if($rgb < 0 || $rgb > 0xFFFFFF, InvalidArgumentException::class, 'Display color must be a 24-bit RGB value.');
        if (isset($this->matches[$rgb])) {
            return $this->matches[$rgb];
        }
        $lab = PerceptualColor::lab($rgb);
        $first = 0;
        $second = 0;
        $firstDistance = INF;
        $secondDistance = INF;
        foreach ($this->colors as $index => $color) {
            $distance = PerceptualColor::deltaE2000($lab, $color);
            if ($distance < $firstDistance) {
                [$second, $secondDistance] = [$first, $firstDistance];
                [$first, $firstDistance] = [$index, $distance];
            } elseif ($distance < $secondDistance) {
                [$second, $secondDistance] = [$index, $distance];
            }
        }
        $match = [$first, $firstDistance, $second, $secondDistance];
        if (count($this->matches) < 32768) {
            $this->matches[$rgb] = $match;
        }

        return $match;
    }
}
