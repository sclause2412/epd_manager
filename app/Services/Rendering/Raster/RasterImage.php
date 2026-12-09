<?php

declare(strict_types=1);

namespace App\Services\Rendering\Raster;

interface RasterImage
{
    public function width(): int;

    public function height(): int;

    public function rotate(float $angle, string $background): void;

    public function rotateNearest(float $angle, string $background): void;

    public function insert(self $image, int $x, int $y): void;

    public function rgb(int $x, int $y): int;

    public function opacity(int $x, int $y): float;

    public function resizeNearest(int $width, int $height): void;

    public function resize(int $width, int $height): void;

    public function crop(int $width, int $height, int $x, int $y): void;

    public function png(): string;
}
