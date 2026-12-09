<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Services\Rendering\Colors\DisplayPalette;
use App\Services\Rendering\Colors\ElementDither;
use App\Services\Rendering\Raster\RasterImage;
use App\Services\Rendering\Raster\RasterPainter;
use App\Support\LogicalColors;
use RuntimeException;

/**
 * @phpstan-type RenderPolicy array{kind: string, method: string, color: string, palette_mode: string, palette_color: string}
 * @phpstan-type DisplayLayer array{type: 'raster', png: string, policy?: RenderPolicy}|array{type: 'barcode'|'qr', element: array<array-key, mixed>}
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
                $raster = ['type' => 'raster', 'png' => $layer['png']];
                if (array_key_exists('policy', $layer)) {
                    $policy = $layer['policy'];
                    throw_unless(is_array($policy)
                        && is_string($policy['kind'] ?? null)
                        && is_string($policy['method'] ?? null)
                        && is_string($policy['color'] ?? null)
                        && is_string($policy['palette_mode'] ?? null)
                        && is_string($policy['palette_color'] ?? null), RuntimeException::class, 'The saved display layer policy is invalid.');
                    $raster['policy'] = [
                        'kind' => $policy['kind'],
                        'method' => $policy['method'],
                        'color' => $policy['color'],
                        'palette_mode' => $policy['palette_mode'],
                        'palette_color' => $policy['palette_color'],
                    ];
                }
                $result[] = $raster;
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
        if (array_any($layers, static fn (array $layer): bool => $layer['type'] === 'raster' && isset($layer['policy']))) {
            return $this->composeElements($basePng, $width, $height, $layers, $colors);
        }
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
    public function reduce(RasterImage $image, DisplayPalette $palette, array $colors, bool $ordered): RasterImage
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

    /**
     * @param  list<DisplayLayer>  $layers
     * @param  list<string>  $colors
     */
    private function composeElements(string $basePng, int $width, int $height, array $layers, array $colors): RasterImage
    {
        $dimensions = $this->painter->inspectImage($basePng);
        $blank = $this->painter->canvas($dimensions['width'], $dimensions['height'], false);
        $canvas = $this->scaler->scale($blank->png(), $width, $height, 0, $colors[0]);
        $palette = new DisplayPalette($colors);
        $owners = str_repeat("\0", $width * $height * 4);
        $policies = [['method' => 'none', 'palette' => $palette]];
        foreach ($layers as $layer) {
            if ($layer['type'] === 'raster') {
                $policy = $layer['policy'] ?? null;
                throw_unless(is_array($policy), RuntimeException::class, 'The display layer policy is missing.');
                throw_unless(in_array($policy['method'], ElementDither::METHODS, true)
                    && in_array($policy['kind'], ['text', 'icon', 'image', 'shape', 'stroke'], true)
                    && in_array($policy['palette_mode'], ['all', 'single'], true), RuntimeException::class, 'The display layer policy is invalid.');
                $png = base64_decode($layer['png'], true);
                throw_unless(is_string($png), RuntimeException::class, 'The saved display layer is invalid.');
                $image = $this->scaler->scale($png, $width, $height, 0, $colors[0], transparent: true);
                $chosen = (int) hexdec(substr(LogicalColors::toHex($policy['color']), 1));
                $harden = $policy['kind'] === 'stroke'
                    || (in_array($policy['kind'], ['text', 'icon'], true)
                        && ($policy['method'] === 'none' || $palette->contains($chosen)));
                if ($harden) {
                    $image = $this->solidMask($image, $colors[$palette->nearest($chosen)], $policy['kind'] === 'stroke');
                    $policy['method'] = 'none';
                }
                $layerPalette = $palette;
                if ($policy['kind'] === 'image' && $policy['palette_mode'] === 'single') {
                    $chosen = (int) hexdec(substr(LogicalColors::toHex($policy['palette_color']), 1));
                    $layerPalette = new DisplayPalette([$colors[0], $colors[$palette->nearest($chosen)]]);
                }
                $policies[] = ['method' => $policy['method'], 'palette' => $layerPalette];
            } else {
                $image = $this->codeImage($layer, $dimensions['width'], $dimensions['height'], $width, $height, $colors, $palette);
                $policies[] = ['method' => 'none', 'palette' => $palette];
            }
            $owner = count($policies) - 1;
            $ownerBytes = pack('V', $owner);
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    if ($image->opacity($x, $y) > 0) {
                        $offset = ($y * $width + $x) * 4;
                        $owners[$offset] = $ownerBytes[0];
                        $owners[$offset + 1] = $ownerBytes[1];
                        $owners[$offset + 2] = $ownerBytes[2];
                        $owners[$offset + 3] = $ownerBytes[3];
                    }
                }
            }
            $canvas->insert($image, 0, 0);
        }

        $dither = new ElementDither($width, $height, $owners);
        $result = $this->painter->canvas($width, $height, false);
        for ($y = 0; $y < $height; $y++) {
            $previous = null;
            $start = 0;
            for ($x = 0; $x <= $width; $x++) {
                $color = null;
                if ($x < $width) {
                    $owner = ElementDither::ownerAt($owners, $y * $width + $x);
                    $policy = $policies[$owner];
                    $color = $dither->color($canvas->rgb($x, $y), $x, $y, $owner, $policy['palette'], $policy['method']);
                }
                if ($color !== $previous) {
                    if ($previous !== null) {
                        $this->painter->line($result, $start, $y, $x - 1, $y, sprintf('#%06X', $previous));
                    }
                    $previous = $color;
                    $start = $x;
                }
            }
        }

        return $result;
    }

    private function solidMask(RasterImage $source, string $color, bool $includePartial = false): RasterImage
    {
        $result = $this->painter->canvas($source->width(), $source->height(), true);
        for ($y = 0; $y < $source->height(); $y++) {
            $start = null;
            for ($x = 0; $x <= $source->width(); $x++) {
                $opacity = $x < $source->width() ? $source->opacity($x, $y) : 0;
                $paint = $includePartial ? $opacity > 0 : $opacity >= 0.5;
                if ($paint && $start === null) {
                    $start = $x;
                } elseif (! $paint && $start !== null) {
                    $this->painter->line($result, $start, $y, $x - 1, $y, $color);
                    $start = null;
                }
            }
        }

        return $result;
    }

    /**
     * @param  array{type: 'barcode'|'qr', element: array<array-key, mixed>}  $layer
     * @param  list<string>  $colors
     */
    private function codeImage(array $layer, int $baseWidth, int $baseHeight, int $width, int $height, array $colors, DisplayPalette $palette): RasterImage
    {
        $element = $layer['element'];
        if ($layer['type'] === 'barcode') {
            $style = is_array($element['style'] ?? null) ? $element['style'] : [];
            $color = $style['color'] ?? '#000000';
            throw_unless(is_string($color), RuntimeException::class, 'Invalid barcode color.');
            $style['color'] = $colors[$palette->nearest((int) hexdec(substr(LogicalColors::toHex($color), 1)))];
            $element['style'] = $style;

            return $this->renderer->displayBarcode($element, $baseWidth, $baseHeight, $width, $height, $colors[$palette->nearest(0xFFFFFF)]);
        }
        $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
        $color = $settings['color'] ?? '#000000';
        throw_unless(is_string($color), RuntimeException::class, 'Invalid QR code color.');
        $inverted = $settings['inverted'] ?? false;
        throw_unless(in_array($inverted, [true, false, 1, 0, '1', '0'], true), RuntimeException::class, 'Invalid QR code inversion.');
        $inverted = in_array($inverted, [true, 1, '1'], true);
        $displayColor = $colors[$palette->nearest((int) hexdec(substr(LogicalColors::toHex($color), 1)))];
        $displayWhite = $colors[$palette->nearest(0xFFFFFF)];

        return $this->renderer->displayQr($element, $baseWidth, $baseHeight, $width, $height, $inverted ? $displayWhite : $displayColor, $inverted ? $displayColor : $displayWhite);
    }
}
