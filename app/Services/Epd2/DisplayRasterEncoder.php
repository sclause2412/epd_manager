<?php

declare(strict_types=1);

namespace App\Services\Epd2;

use App\Services\Rendering\Colors\DisplayPalette;
use App\Services\Rendering\DisplayBarcodeComposer;
use App\Services\Rendering\DisplayImageScaler;
use App\Support\ContentDimensionValidator;
use App\Support\LogicalColors;
use RuntimeException;

/** @phpstan-import-type DisplayLayer from DisplayBarcodeComposer */
final class DisplayRasterEncoder
{
    public function __construct(
        private readonly DisplayImageScaler $scaler,
        private readonly Epd2Encoder $encoder,
        private readonly DisplayBarcodeComposer $barcodes,
    ) {}

    /**
     * @param  list<string>  $colors
     * @param  list<DisplayLayer>  $layers
     * @return array{resized: string, reduced: string, composite: string}
     */
    public function previewStages(
        string $basePng,
        int $displayWidth,
        int $displayHeight,
        int $rotation,
        array $colors,
        bool $orderedDithering,
        array $layers = [],
    ): array {
        $palette = new DisplayPalette($colors);
        [$width, $height] = ContentDimensionValidator::contentOrientedDisplayDimensions($displayWidth, $displayHeight, $rotation);
        $resized = $this->scaler->scale($basePng, $displayWidth, $displayHeight, $rotation, $colors[0]);
        $normalLayers = array_values(array_filter($layers, static fn (array $layer): bool => $layer['type'] === 'raster'));
        $reduced = $normalLayers === []
            ? $this->barcodes->reduce($resized, $palette, $colors, $orderedDithering)
            : $this->barcodes->compose($basePng, $width, $height, $normalLayers, $colors, $orderedDithering);
        $composite = $layers === []
            ? $reduced
            : $this->barcodes->compose($basePng, $width, $height, $layers, $colors, $orderedDithering);

        return [
            'resized' => $resized->png(),
            'reduced' => $reduced->png(),
            'composite' => $composite->png(),
        ];
    }

    /**
     * @param  list<string|null>  $planeColors
     * @param  list<DisplayLayer>  $layers
     */
    public function encode(
        string $basePng,
        int $displayWidth,
        int $displayHeight,
        int $rotation,
        string $background,
        array $planeColors,
        bool $orderedDithering,
        int $version = 1,
        array $layers = [],
    ): string {
        [$width, $height] = ContentDimensionValidator::contentOrientedDisplayDimensions($displayWidth, $displayHeight, $rotation);
        throw_unless(in_array($version, [1, 2], true), RuntimeException::class, 'Invalid EPD2 format version.');
        $count = count($planeColors);
        throw_if($count < 1 || $count > 255, RuntimeException::class, 'Invalid EPD2 color count.');
        throw_if(ImageProcessor::totalSize($displayWidth, $displayHeight, $count) > Epd2Encoder::MAX_BYTES, RuntimeException::class, 'The EPD2 output exceeds the 50 MB limit.');
        $background = LogicalColors::toHex($background);
        $colors = [$background];
        $planeIndexes = [null];
        $seen = [$background => true];
        foreach ($planeColors as $index => $color) {
            if ($color !== null) {
                $color = LogicalColors::toHex($color);
                if (isset($seen[$color])) {
                    continue;
                }
                $seen[$color] = true;
                $colors[] = $color;
                $planeIndexes[] = $index;
            }
        }
        $palette = new DisplayPalette($colors);
        $image = $layers === []
            ? $this->scaler->scale($basePng, $displayWidth, $displayHeight, $rotation, $background)
            : $this->barcodes->compose($basePng, $width, $height, $layers, $colors, $orderedDithering);
        $orderedDithering = $orderedDithering && $layers === [];

        return $this->encoder->encode(
            $image,
            $count,
            function (int $rgb, int $x, int $y) use ($palette, $planeIndexes, $orderedDithering): ?int {
                $index = $orderedDithering ? $palette->ordered($rgb, $x, $y) : $palette->nearest($rgb);

                return $planeIndexes[$index];
            },
            $rotation,
            $version,
        );
    }

    /**
     * @param  list<string|null>  $planeColors
     */
    public function encodeV1(
        string $basePng,
        int $displayWidth,
        int $displayHeight,
        int $rotation,
        string $background,
        array $planeColors,
        bool $orderedDithering,
    ): string {
        return $this->encode(
            $basePng,
            $displayWidth,
            $displayHeight,
            $rotation,
            $background,
            $planeColors,
            $orderedDithering,
            1,
        );
    }

    /**
     * @param  list<string|null>  $planeColors
     */
    public function encodeV2(
        string $basePng,
        int $displayWidth,
        int $displayHeight,
        int $rotation,
        string $background,
        array $planeColors,
        bool $orderedDithering,
    ): string {
        return $this->encode(
            $basePng,
            $displayWidth,
            $displayHeight,
            $rotation,
            $background,
            $planeColors,
            $orderedDithering,
            2,
        );
    }
}
