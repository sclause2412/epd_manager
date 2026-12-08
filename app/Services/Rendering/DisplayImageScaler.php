<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Services\Rendering\Raster\RasterImage;
use App\Services\Rendering\Raster\RasterPainter;
use App\Support\ContentDimensionValidator;
use App\Support\LogicalColors;

final class DisplayImageScaler
{
    public function __construct(private readonly RasterPainter $painter) {}

    public function scale(string $basePng, int $displayWidth, int $displayHeight, int $rotation, string $background, bool $transparent = false): RasterImage
    {
        [$width, $height] = ContentDimensionValidator::contentOrientedDisplayDimensions($displayWidth, $displayHeight, $rotation);
        $image = $this->painter->readBinary($basePng);
        ContentDimensionValidator::validateBaseDimensions($image->width(), $image->height());

        $factor = min($width / $image->width(), $height / $image->height());
        $scaledWidth = min($width, max(1, (int) round($image->width() * $factor)));
        $scaledHeight = min($height, max(1, (int) round($image->height() * $factor)));
        if ($scaledWidth !== $image->width() || $scaledHeight !== $image->height()) {
            $image->resize($scaledWidth, $scaledHeight);
        }

        $canvas = $this->painter->canvas($width, $height, $transparent);
        if (! $transparent) {
            $background = LogicalColors::toHex($background);
            $this->painter->shape($canvas, 'rectangle', $background, $background, 0, []);
        }
        $canvas->insert($image, intdiv($width - $scaledWidth, 2), intdiv($height - $scaledHeight, 2));

        return $canvas;
    }
}
