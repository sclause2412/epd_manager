<?php

declare(strict_types=1);

namespace App\Services\Rendering\Raster;

interface RasterPainter
{
    public function canvas(int $width, int $height, bool $transparent): RasterImage;

    public function checkerboard(int $width, int $height, string $color): RasterImage;

    public function readPng(string $path): RasterImage;

    public function readBinary(string $bytes): RasterImage;

    /** @return array{width: int, height: int, type: string} */
    public function inspectImage(string $bytes): array;

    public function normalizeImage(string $bytes, int $width, int $height): string;

    public function icon(string $character, int $size, string $color): RasterImage;

    public function line(RasterImage $image, int $x1, int $y1, int $x2, int $y2, string $color, int $width = 1): void;

    /**
     * @param  array<int, int>  $points
     * @param  array{}|array{fill_type: string, fill_color_2: string, gradient_type: string, gradient_angle: float, gradient_center_x: float, gradient_center_y: float}  $options
     */
    public function shape(RasterImage $image, string $shape, string $fill, string $stroke, int $strokeWidth, array $points, array $options = []): void;

    public function text(RasterImage $image, string $text, int $x, int $baseline, string $fontPath, int $fontSize, string $color): void;

    public function bitmapText(string $text, string $color, int $font = 5, bool $transparent = false): RasterImage;

    /**
     * @return array{left: int, right: int, top: int, bottom: int}
     */
    public function textBounds(string $text, string $fontPath, int $fontSize): array;
}
