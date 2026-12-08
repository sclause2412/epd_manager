<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Services\Rendering\Colors\DisplayPalette;
use App\Services\Rendering\Raster\RasterImage;
use App\Services\Rendering\Raster\RasterPainter;
use App\Support\LogicalColors;
use RuntimeException;

/**
 * @phpstan-type DisplayLayer array{type: 'raster', png: string}|array{type: 'barcode'|'qr', element: array<array-key, mixed>}
 */
final class DisplayBarcodeComposer
{
    public function __construct(
        private readonly ContentLayoutRenderer $renderer,
        private readonly DisplayImageScaler $scaler,
        private readonly RasterPainter $painter,
    ) {}

    /** @return list<DisplayLayer> */
    public static function decodeLayers(string $json): array
    {
        $layers = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        throw_unless(is_array($layers) && array_is_list($layers), RuntimeException::class, 'The saved display layers are invalid.');
        $result = [];
        foreach ($layers as $layer) {
            throw_unless(is_array($layer), RuntimeException::class, 'The saved display layer is invalid.');
            if (($layer['type'] ?? null) === 'raster' && is_string($layer['png'] ?? null)) {
                $result[] = ['type' => 'raster', 'png' => $layer['png']];
            } elseif (($layer['type'] ?? null) === 'barcode' && is_array($layer['element'] ?? null)) {
                $result[] = ['type' => 'barcode', 'element' => $layer['element']];
            } elseif (($layer['type'] ?? null) === 'qr' && is_array($layer['element'] ?? null)) {
                $result[] = ['type' => 'qr', 'element' => $layer['element']];
            } else {
                throw new RuntimeException('The saved display layer is invalid.');
            }
        }

        return $result;
    }

    /**
     * @param  list<DisplayLayer>  $layers
     * @param  list<string>  $colors
     */
    public function compose(string $basePng, int $width, int $height, array $layers, array $colors, bool $orderedDithering): RasterImage
    {
        $dimensions = $this->painter->inspectImage($basePng);
        $canvas = $this->painter->canvas($width, $height, false);
        $this->painter->shape($canvas, 'rectangle', $colors[0], $colors[0], 0, []);
        $palette = new DisplayPalette($colors);
        foreach ($layers as $layer) {
            if (in_array($layer['type'], ['barcode', 'qr'], true)) {
                $element = $layer['element'];
                if ($layer['type'] === 'barcode') {
                    $style = is_array($element['style'] ?? null) ? $element['style'] : [];
                    $color = $style['color'] ?? '#000000';
                    throw_unless(is_string($color), RuntimeException::class, 'Invalid barcode color.');
                    $style['color'] = $colors[$palette->nearest((int) hexdec(substr(LogicalColors::toHex($color), 1)))];
                    $element['style'] = $style;
                    $image = $this->renderer->displayBarcode(
                        $element, $dimensions['width'], $dimensions['height'], $width, $height,
                        $colors[$palette->nearest(0xFFFFFF)],
                    );
                } else {
                    $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
                    $color = $settings['color'] ?? '#000000';
                    throw_unless(is_string($color), RuntimeException::class, 'Invalid QR code color.');
                    $inverted = $settings['inverted'] ?? false;
                    throw_unless(in_array($inverted, [true, false, 1, 0, '1', '0'], true), RuntimeException::class, 'Invalid QR code inversion.');
                    $inverted = in_array($inverted, [true, 1, '1'], true);
                    $displayColor = $colors[$palette->nearest((int) hexdec(substr(LogicalColors::toHex($color), 1)))];
                    $displayWhite = $colors[$palette->nearest(0xFFFFFF)];
                    $image = $this->renderer->displayQr(
                        $element,
                        $dimensions['width'],
                        $dimensions['height'],
                        $width,
                        $height,
                        $inverted ? $displayWhite : $displayColor,
                        $inverted ? $displayColor : $displayWhite,
                    );
                }
            } else {
                $png = base64_decode($layer['png'], true);
                throw_unless(is_string($png), RuntimeException::class, 'The saved display layer is invalid.');
                $image = $this->scaler->scale($png, $canvas->width(), $canvas->height(), 0, $colors[0], transparent: true);
            }
            $canvas->insert($image, 0, 0);
            if ($layer['type'] === 'raster') {
                $canvas = $this->reduce($canvas, $palette, $colors, $orderedDithering);
            }
        }

        return $canvas;
    }

    /** @param list<string> $colors */
    private function reduce(RasterImage $image, DisplayPalette $palette, array $colors, bool $ordered): RasterImage
    {
        $result = $this->painter->canvas($image->width(), $image->height(), false);
        for ($y = 0; $y < $image->height(); $y++) {
            $start = 0;
            $previous = null;
            for ($x = 0; $x <= $image->width(); $x++) {
                $index = null;
                if ($x < $image->width()) {
                    $rgb = $image->rgb($x, $y);
                    $index = $ordered ? $palette->ordered($rgb, $x, $y) : $palette->nearest($rgb);
                }
                if ($index === $previous) {
                    continue;
                }
                if ($previous !== null) {
                    $this->painter->line($result, $start, $y, $x - 1, $y, $colors[$previous]);
                }
                $start = $x;
                $previous = $index;
            }
        }

        return $result;
    }
}
