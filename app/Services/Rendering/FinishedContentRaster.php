<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Models\Content;
use App\Services\Rendering\Colors\DisplayPalette;
use App\Services\Rendering\Colors\ElementDither;
use App\Support\ContentPalette;
use RuntimeException;

final class FinishedContentRaster implements FinishedRasterizer
{
    public function __construct(private readonly ContentLayoutRenderer $renderer) {}

    /**
     * The palette order is also the persistent pixel-index order in the PNG.
     *
     * @param  array<string, array{name: string, hex: string}>  $palette
     * @return array<string, array{name: string, hex: string}>
     */
    public static function orderedPalette(array $palette): array
    {
        $white = array_filter($palette, static fn (array $color): bool => strtolower(trim($color['name'])) === 'white');
        throw_unless(count($white) === 1 && count($palette) > 1 && count($palette) <= 256, RuntimeException::class, 'The content palette is invalid.');

        return $white + array_diff_key($palette, $white);
    }

    /**
     * @param  list<array<array-key, mixed>>  $elements
     * @param  array<string, array{name: string, hex: string}>  $palette
     * @param  array<int, array{image: ?string, warning: ?string}>  $images
     */
    public function render(Content $content, array $elements, array $palette, array $images): string
    {
        return $this->renderWithPixelIndices($content, $elements, $palette, $images)['png'];
    }

    /**
     * @param  list<array<array-key, mixed>>  $elements
     * @param  array<string, array{name: string, hex: string}>  $palette
     * @param  array<int, array{image: ?string, warning: ?string}>  $images
     * @return array{png: string, pixelIndices: string}
     */
    public function renderWithPixelIndices(Content $content, array $elements, array $palette, array $images): array
    {
        $this->renderer->resetTextBoundsCache();
        $palette = self::orderedPalette($palette);
        $ids = array_keys($palette);
        $hex = array_column(array_values($palette), 'hex');
        $colors = new DisplayPalette($hex);
        $width = $content->base_width;
        $height = $content->base_height;
        throw_if($width < 1 || $height < 1, RuntimeException::class, 'The finished content dimensions are invalid.');
        $pixelIndices = str_repeat("\0", $width * $height);
        $image = imagecreate($width, $height);
        throw_unless($image !== false, RuntimeException::class, 'The finished content image could not be created.');
        foreach ($hex as $index => $color) {
            $rgb = $colors->rgb($index);
            throw_unless(imagecolorallocate($image, ($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255) === $index, RuntimeException::class, 'The finished content palette could not be created.');
        }

        $resolved = ContentPalette::resolveElements($elements, $palette);
        foreach ($elements as $index => $element) {
            if (($element['enabled'] ?? true) === false) {
                continue;
            }
            $type = $element['type'] ?? 'text';
            throw_unless(is_string($type) && in_array($type, ['text', 'image', 'shape', 'icon', 'qr', 'barcode', ...ContentPalette::PLACEHOLDER_TYPES], true), RuntimeException::class, 'The content contains an unsupported element.');
            $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
            $style = is_array($element['style'] ?? null) ? $element['style'] : [];
            $resolvedElement = $resolved[$index];
            $resolvedSettings = is_array($resolvedElement['settings'] ?? null) ? $resolvedElement['settings'] : [];
            $resolvedStyle = is_array($resolvedElement['style'] ?? null) ? $resolvedElement['style'] : [];
            $layers = [];
            $gradientMarker = null;
            $gradientEndIndex = null;
            [$left, $top, $right, $bottom] = $this->elementBounds($element, $width, $height);
            $region = $left <= $right && $top <= $bottom
                ? [$left, $top, $right - $left + 1, $bottom - $top + 1]
                : null;
            $originX = $region[0] ?? 0;
            $originY = $region[1] ?? 0;

            if (in_array($type, ContentPalette::PLACEHOLDER_TYPES, true)) {
                $resolvedElement['placeholder_color'] = '#000000';
                $layers[] = [$resolvedElement, 'code', 'none', $this->colorIndex($ids, ContentPalette::placeholderColorId($palette)), null];
            } elseif ($type === 'qr' || $type === 'barcode') {
                $id = $type === 'qr' ? ($settings['color'] ?? null) : ($style['color'] ?? null);
                $colorIndex = $this->colorIndex($ids, $id);
                if ($type === 'qr') {
                    $resolvedSettings['color'] = '#000000';
                    $resolvedElement['settings'] = $resolvedSettings;
                } else {
                    $resolvedStyle['color'] = '#000000';
                    $resolvedElement['style'] = $resolvedStyle;
                }
                $layers[] = [$resolvedElement, 'code', 'none', $colorIndex, null];
            } elseif ($type === 'shape') {
                $line = ($settings['shape'] ?? 'rectangle') === 'line';
                if (! $line && ($settings['fill_type'] ?? 'solid') !== 'none') {
                    $fill = $resolvedElement;
                    $fillSettings = $resolvedSettings;
                    $fillSettings['stroke_width'] = 0;
                    $fill['settings'] = $fillSettings;
                    $fillIndex = $this->colorIndex($ids, $settings['fill_color'] ?? null);
                    $fillType = $settings['fill_type'] ?? 'solid';
                    if ($fillType === 'gradient') {
                        $gradientEndIndex = $this->colorIndex($ids, $settings['fill_color_2'] ?? null);
                        if ($fillIndex !== $gradientEndIndex && $colors->rgb($fillIndex) === $colors->rgb($gradientEndIndex)) {
                            $marker = $fill;
                            $markerSettings = $fillSettings;
                            $markerSettings['fill_color'] = '#000000';
                            $markerSettings['fill_color_2'] = '#FFFFFF';
                            $marker['settings'] = $markerSettings;
                            $markerPng = $this->renderer->render([$marker], $width, $height, language: $content->language, contentId: $content->id, transparent: true, region: $region, reuseTextBounds: true);
                            $gradientMarker = imagecreatefromstring($markerPng);
                            throw_unless($gradientMarker !== false && imageistruecolor($gradientMarker), RuntimeException::class, 'The gradient identity mask could not be decoded.');
                        }
                    }
                    $layers[] = [$fill, $fillType === 'solid' ? 'solid' : 'gradient', $settings['dithering'] ?? 'blue-noise', $fillIndex, null];
                }
                $strokeWidth = $settings['stroke_width'] ?? 1;
                throw_unless(is_numeric($strokeWidth), RuntimeException::class, 'The shape stroke width is invalid.');
                if ((int) $strokeWidth > 0) {
                    $stroke = $resolvedElement;
                    $strokeSettings = $resolvedSettings;
                    $strokeSettings['fill_type'] = 'none';
                    $stroke['settings'] = $strokeSettings;
                    $layers[] = [$stroke, 'solid', 'none', $this->colorIndex($ids, $settings['stroke_color'] ?? null), null];
                }
            } elseif ($type === 'image') {
                throw_unless(in_array($settings['palette_mode'] ?? 'all', ['all', 'single'], true), RuntimeException::class, 'The image palette mode is invalid.');
                $single = ($settings['palette_mode'] ?? 'all') === 'single'
                    ? $this->colorIndex($ids, $settings['palette_color'] ?? null)
                    : null;
                $layers[] = [$resolvedElement, 'image', $settings['dithering'] ?? 'blue-noise', null, $single];
            } else {
                $layers[] = [$resolvedElement, 'solid', 'none', $this->colorIndex($ids, $style['color'] ?? null), null];
            }

            foreach ($layers as [$layer, $kind, $method, $fixedIndex, $singleIndex]) {
                throw_unless(is_string($method) && in_array($method, ElementDither::METHODS, true), RuntimeException::class, 'Invalid element dithering method.');
                $png = $this->renderer->render(
                    [$layer], $width, $height, language: $content->language, contentId: $content->id,
                    resolvedImages: isset($images[$index]) ? [$images[$index]] : [], transparent: true, region: $region, reuseTextBounds: true,
                );
                $raster = imagecreatefromstring($png);
                throw_unless($raster !== false, RuntimeException::class, 'The element image could not be decoded.');
                if (! imageistruecolor($raster)) {
                    throw_unless(imagepalettetotruecolor($raster), RuntimeException::class, 'The element image could not be converted.');
                }
                $needsDiffusion = ($kind === 'image' || ($kind === 'gradient' && $gradientMarker === null))
                    && in_array($method, ['floyd-steinberg', 'atkinson', 'jarvis', 'stucki'], true);
                $owners = '';
                if ($needsDiffusion) {
                    $owners = str_repeat("\0", $width * $height * 4);
                    for ($y = $top; $y <= $bottom; $y++) {
                        for ($x = $left; $x <= $right; $x++) {
                            $pixel = imagecolorat($raster, $x - $originX, $y - $originY);
                            throw_unless(is_int($pixel), RuntimeException::class, 'An element pixel could not be read.');
                            if ((($pixel >> 24) & 127) !== 127) {
                                $owners[($y * $width + $x) * 4] = "\1";
                            }
                        }
                    }
                }
                $indexes = $singleIndex === null ? array_keys($hex) : array_values(array_unique([0, $singleIndex]));
                $layerPalette = $singleIndex === null ? $colors : new DisplayPalette(array_map(static fn (int $i): string => $hex[$i], $indexes));
                $dither = new ElementDither($width, $height, $owners);
                for ($y = $top; $y <= $bottom; $y++) {
                    for ($x = $left; $x <= $right; $x++) {
                        $rgb = imagecolorat($raster, $x - $originX, $y - $originY);
                        throw_unless(is_int($rgb), RuntimeException::class, 'An element pixel could not be read.');
                        if ((($rgb >> 24) & 127) === 127) {
                            continue;
                        }
                        $rgb &= 0xFFFFFF;
                        if ($kind === 'solid') {
                            $pixel = $fixedIndex;
                        } elseif ($kind === 'code') {
                            $pixel = $rgb === 0xFFFFFF ? 0 : $fixedIndex;
                        } elseif ($kind === 'gradient' && $gradientMarker !== null) {
                            $marker = imagecolorat($gradientMarker, $x - $originX, $y - $originY);
                            throw_unless(is_int($marker), RuntimeException::class, 'A gradient identity pixel could not be read.');
                            $pixel = ($marker & 255) < 128 ? $fixedIndex : $gradientEndIndex;
                        } else {
                            $pixel = $indexes[$dither->index($rgb, $x, $y, 1, $layerPalette, $method)];
                            if ($kind === 'gradient' && $colors->rgb($pixel) === $rgb) {
                                throw_unless(is_int($gradientEndIndex), RuntimeException::class, 'The gradient colors are invalid.');
                                if ($rgb === $colors->rgb($fixedIndex)) {
                                    $pixel = $fixedIndex;
                                } elseif ($rgb === $colors->rgb($gradientEndIndex)) {
                                    $pixel = $gradientEndIndex;
                                }
                            }
                        }
                        throw_unless(imagesetpixel($image, $x, $y, $pixel), RuntimeException::class, 'A finished content pixel could not be written.');
                        $pixelIndices[$y * $width + $x] = chr($pixel);
                    }
                }
            }
        }

        ob_start();
        $encoded = imagepng($image);
        $png = ob_get_clean();
        throw_unless($encoded && is_string($png), RuntimeException::class, 'The finished content image could not be encoded.');

        return ['png' => $png, 'pixelIndices' => $pixelIndices];
    }

    /**
     * @param  array<array-key, mixed>  $element
     * @return array{int, int, int, int}
     */
    private function elementBounds(array $element, int $width, int $height): array
    {
        $anchors = [
            'top-left' => [0.0, 0.0], 'top-center' => [0.5, 0.0], 'top-right' => [1.0, 0.0],
            'center-left' => [0.0, 0.5], 'center' => [0.5, 0.5], 'center-right' => [1.0, 0.5],
            'bottom-left' => [0.0, 1.0], 'bottom-center' => [0.5, 1.0], 'bottom-right' => [1.0, 1.0],
        ];
        $anchor = $element['anchor'] ?? 'top-left';
        [$anchorX, $anchorY] = is_string($anchor) ? ($anchors[$anchor] ?? $anchors['top-left']) : $anchors['top-left'];
        $elementWidth = $this->elementNumber($element, 'width', 160);
        $elementHeight = $this->elementNumber($element, 'height', 48);
        $x = $this->elementNumber($element, 'x', 0);
        $y = $this->elementNumber($element, 'y', 0);
        $angle = deg2rad($this->elementNumber($element, 'rotation', 0));
        $cosine = cos($angle);
        $sine = sin($angle);
        $pointsX = [];
        $pointsY = [];
        foreach ([-$elementWidth * $anchorX, $elementWidth * (1 - $anchorX)] as $dx) {
            foreach ([-$elementHeight * $anchorY, $elementHeight * (1 - $anchorY)] as $dy) {
                $pointsX[] = $x + $cosine * $dx - $sine * $dy;
                $pointsY[] = $y + $sine * $dx + $cosine * $dy;
            }
        }

        return [
            max(0, (int) floor(min($pointsX)) - 3),
            max(0, (int) floor(min($pointsY)) - 3),
            min($width - 1, (int) ceil(max($pointsX)) + 3),
            min($height - 1, (int) ceil(max($pointsY)) + 3),
        ];
    }

    /** @param array<array-key, mixed> $element */
    private function elementNumber(array $element, string $field, int $default): float
    {
        $value = $element[$field] ?? $default;
        throw_unless(is_numeric($value), RuntimeException::class, 'The content element geometry is invalid.');

        return (float) $value;
    }

    /** @param list<string> $ids */
    private function colorIndex(array $ids, mixed $id): int
    {
        $index = is_string($id) ? array_search($id, $ids, true) : false;
        throw_unless(is_int($index), RuntimeException::class, 'An element color is not assigned to this content.');

        return $index;
    }
}
