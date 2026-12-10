<?php

declare(strict_types=1);

namespace App\Services\Epd2;

final class ImageProcessor
{
    private const HEADER_SIZE = 5;

    public static function planeSize(int $width, int $height): int
    {
        return intdiv(($width * $height) + 7, 8);
    }

    public static function totalSize(int $width, int $height, int $colorCount): int
    {
        return self::HEADER_SIZE + (self::planeSize($width, $height) * $colorCount);
    }
}
