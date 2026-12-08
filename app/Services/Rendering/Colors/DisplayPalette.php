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

    /** @var array<int, array{int, float, int, float}> */
    private array $matches = [];

    /** @param list<string> $colors */
    public function __construct(array $colors)
    {
        throw_if($colors === [], InvalidArgumentException::class, 'A display palette must contain a background color.');
        $this->colors = array_map(
            fn (string $color): array => PerceptualColor::lab((int) hexdec(substr(LogicalColors::toHex($color), 1))),
            $colors,
        );
    }

    public function nearest(int $rgb): int
    {
        return $this->closest($rgb)[0];
    }

    public function ordered(int $rgb, int $x, int $y): int
    {
        throw_if($x < 0 || $y < 0, InvalidArgumentException::class, 'Display pixel coordinates must be non-negative.');
        [$first, $firstDistance, $second, $secondDistance] = $this->closest($rgb);
        if ($firstDistance === 0.0 || $first === $second) {
            return $first;
        }
        $threshold = (self::BAYER[$y % 4][$x % 4] + 0.5) / 16;

        return $threshold < $firstDistance / ($firstDistance + $secondDistance) ? $second : $first;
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
        if (count($this->matches) < 4096) {
            $this->matches[$rgb] = $match;
        }

        return $match;
    }
}
