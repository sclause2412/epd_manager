<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Services\Elements\BarcodePattern;
use App\Services\Elements\DateTimeFormats;
use App\Services\Elements\QrCodeMatrix;
use App\Services\Elements\QrCodePayload;
use App\Services\Fonts\LucideFont;
use App\Services\Fonts\ManagedFontCatalog;
use App\Services\Images\ContentImages;
use App\Services\Images\ExternalImages;
use App\Services\Rendering\Raster\RasterImage;
use App\Services\Rendering\Raster\RasterPainter;
use App\Support\ContentDimensionValidator;
use App\Support\ContentPalette;
use App\Support\LogicalColors;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class ContentLayoutRenderer
{
    private const ANCHORS = [
        'top-left' => [0.0, 0.0],
        'top-center' => [0.5, 0.0],
        'top-right' => [1.0, 0.0],
        'center-left' => [0.0, 0.5],
        'center' => [0.5, 0.5],
        'center-right' => [1.0, 0.5],
        'bottom-left' => [0.0, 1.0],
        'bottom-center' => [0.5, 1.0],
        'bottom-right' => [1.0, 1.0],
    ];

    /** @var list<string> */
    private array $imageWarnings = [];

    private bool $missingImages = false;

    /** @var array<string, array{left: int, right: int, top: int, bottom: int}> */
    private array $textBoundsCache = [];

    public function __construct(
        private readonly RasterPainter $painter,
        private readonly ContentImages $contentImages,
        private readonly ExternalImages $externalImages,
    ) {}

    /** @return list<string> */
    public function imageWarnings(): array
    {
        return $this->imageWarnings;
    }

    public function hasMissingImages(): bool
    {
        return $this->missingImages;
    }

    public function resetTextBoundsCache(): void
    {
        $this->textBoundsCache = [];
    }

    /**
     * @param  array<int, mixed>  $elements
     * @param  array<int, array{image: ?string, warning: ?string}>|null  $resolvedImages
     * @param  array{int, int, int, int}|null  $region
     */
    public function render(
        array $elements,
        int $width,
        int $height,
        int $rotation = 0,
        bool $showElementBounds = false,
        string $language = 'en',
        ?string $contentId = null,
        bool $showMissingImagePlaceholders = false,
        ?array $resolvedImages = null,
        bool $transparent = false,
        ?array $region = null,
        bool $reuseTextBounds = false,
    ): string {
        if (! $reuseTextBounds) {
            $this->resetTextBoundsCache();
        }
        $this->imageWarnings = [];
        $this->missingImages = false;
        ContentDimensionValidator::validateBaseDimensions($width, $height);
        throw_unless(in_array($rotation, [0, 90, 180, 270], true), RuntimeException::class, 'Invalid content rotation.');

        [$originX, $originY, $canvasWidth, $canvasHeight] = $region ?? [0, 0, $width, $height];
        throw_if($originX < 0 || $originY < 0 || $canvasWidth < 1 || $canvasHeight < 1
            || $originX + $canvasWidth > $width || $originY + $canvasHeight > $height
            || ($region !== null && ($rotation !== 0 || $showElementBounds)), RuntimeException::class, 'Invalid content rendering region.');
        $canvas = $this->painter->canvas($canvasWidth, $canvasHeight, $transparent);

        $renderedAt = now(config()->string('app.timezone'))->toImmutable();
        foreach ($elements as $index => $element) {
            throw_unless(is_array($element), RuntimeException::class, 'Content layout elements must contain objects.');

            if (($element['enabled'] ?? true) === false) {
                continue;
            }

            $this->renderElement($canvas, $element, $renderedAt, $language, $contentId, $width, $height, $showMissingImagePlaceholders, $resolvedImages[$index] ?? null, $originX, $originY);
        }

        if ($showElementBounds) {
            foreach ($elements as $element) {
                if (($element['enabled'] ?? true) !== false) {
                    $this->renderElementBounds($canvas, $element);
                }
            }
        }

        if ($rotation !== 0) {
            $canvas->rotate($rotation, '#ffffff');
        }

        $png = $canvas->png();
        throw_unless(str_starts_with($png, "\x89PNG\r\n\x1a\n"), RuntimeException::class, 'Could not read the encoded content preview image.');

        return $png;
    }

    /** @param array<array-key, mixed> $element */
    public function displayBarcode(array $element, int $baseWidth, int $baseHeight, int $width, int $height, string $background = '#FFFFFF'): RasterImage
    {
        $this->resetTextBoundsCache();
        $factor = min($width / $baseWidth, $height / $baseHeight);
        $elementWidth = max(1, (int) round($this->boundedInteger($element['width'] ?? 160, 1, 4000, 'element width') * $factor));
        $elementHeight = max(1, (int) round($this->boundedInteger($element['height'] ?? 48, 1, 4000, 'element height') * $factor));
        throw_if($elementWidth * $elementHeight > 4000 * 4000, RuntimeException::class, 'The scaled barcode element exceeds the raster size limit.');
        $layer = $this->painter->canvas($elementWidth, $elementHeight, true);
        $this->drawBarcode(
            $layer,
            is_array($element['settings'] ?? null) ? $element['settings'] : [],
            is_array($element['style'] ?? null) ? $element['style'] : [],
            $background,
        );
        $canvas = $this->painter->canvas($width, $height, true);
        $this->compositeElement(
            $canvas,
            $layer,
            $elementWidth,
            $elementHeight,
            $this->boundedNumber($element['x'] ?? 0, -4000, 4000, 'element x position') * $factor + intdiv($width - (int) round($baseWidth * $factor), 2),
            $this->boundedNumber($element['y'] ?? 0, -4000, 4000, 'element y position') * $factor + intdiv($height - (int) round($baseHeight * $factor), 2),
            is_string($element['anchor'] ?? null) ? $element['anchor'] : 'top-left',
            $this->boundedNumber($element['rotation'] ?? 0, -3600, 3600, 'element rotation'),
            sharp: true,
        );

        return $canvas;
    }

    /** @param array<array-key, mixed> $element */
    public function displayQr(array $element, int $baseWidth, int $baseHeight, int $width, int $height, string $foreground, string $background): RasterImage
    {
        $factor = min($width / $baseWidth, $height / $baseHeight);
        $elementWidth = max(1, (int) round($this->boundedInteger($element['width'] ?? 160, 1, 4000, 'element width') * $factor));
        $elementHeight = max(1, (int) round($this->boundedInteger($element['height'] ?? 48, 1, 4000, 'element height') * $factor));
        throw_if($elementWidth * $elementHeight > 4000 * 4000, RuntimeException::class, 'The scaled QR code element exceeds the raster size limit.');
        $layer = $this->painter->canvas($elementWidth, $elementHeight, true);
        $this->drawQrCode(
            $layer,
            is_array($element['settings'] ?? null) ? $element['settings'] : [],
            $foreground,
            $background,
        );
        $canvas = $this->painter->canvas($width, $height, true);
        $this->compositeElement(
            $canvas,
            $layer,
            $elementWidth,
            $elementHeight,
            $this->boundedNumber($element['x'] ?? 0, -4000, 4000, 'element x position') * $factor + intdiv($width - (int) round($baseWidth * $factor), 2),
            $this->boundedNumber($element['y'] ?? 0, -4000, 4000, 'element y position') * $factor + intdiv($height - (int) round($baseHeight * $factor), 2),
            is_string($element['anchor'] ?? null) ? $element['anchor'] : 'top-left',
            $this->boundedNumber($element['rotation'] ?? 0, -3600, 3600, 'element rotation'),
            sharp: true,
        );

        return $canvas;
    }

    /**
     * @param  array<array-key, mixed>  $settings
     * @return array{image: ?string, warning: ?string}
     */
    public function resolveImage(array $settings, ?string $contentId, int $contentWidth, int $contentHeight): array
    {
        $source = $settings['source_type'] ?? 'upload';
        if ($source === 'url' && is_string($settings['url'] ?? null) && $settings['url'] !== '') {
            return $this->externalImages->get($settings['url'], $contentWidth, $contentHeight);
        }
        if ($source === 'upload' && is_string($settings['asset'] ?? null) && $settings['asset'] !== '') {
            try {
                throw_unless(is_string($contentId), RuntimeException::class, 'The content image context is missing.');

                return ['image' => $this->contentImages->read($contentId, $settings['asset']), 'warning' => null];
            } catch (RuntimeException $exception) {
                Log::warning('Content image could not be read.', ['reason' => $exception->getMessage()]);

                return ['image' => null, 'warning' => $exception->getMessage()];
            }
        }
        throw_unless(in_array($source, ['url', 'upload'], true), RuntimeException::class, 'Invalid image source.');

        return ['image' => null, 'warning' => (string) __('No image source has been selected.')];
    }

    /** @param array<array-key, mixed> $settings */
    public function dateTimeElementText(array $settings, CarbonImmutable $renderedAt, string $language): string
    {
        return $this->dateTimeText($settings, $renderedAt, $this->elementLanguage($settings, $language));
    }

    /**
     * @param  array<array-key, mixed>  $element
     */
    private function renderElementBounds(RasterImage $canvas, array $element): void
    {
        $width = $this->boundedInteger($element['width'] ?? 160, 1, 4000, 'element width');
        $height = $this->boundedInteger($element['height'] ?? 48, 1, 4000, 'element height');
        $layer = $this->painter->canvas($width, $height, true);

        $this->drawElementBorder($layer);
        $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
        $shape = $settings['shape'] ?? 'rectangle';
        if (($element['type'] ?? null) === 'shape' && in_array($shape, ['circle', 'polygon', 'star'], true)) {
            $strokeWidth = $shape === 'circle' ? 1 : min(
                max(1, $this->boundedInteger($settings['stroke_width'] ?? 1, 0, 100, 'shape stroke width')),
                $width,
                $height,
            );
            $radiusX = ($width - $strokeWidth) / 2;
            $radiusY = ($height - $strokeWidth) / 2;
            $this->drawShapeGuide($layer, $radiusX, $radiusY, '#FF0000');
            if ($shape === 'star') {
                $ratio = $this->boundedNumber($settings['inner_radius_ratio'] ?? 0.45, 0.01, 0.99, 'star radius ratio');
                $this->drawShapeGuide($layer, $radiusX * $ratio, $radiusY * $ratio, '#00FF00');
            }
        }
        $this->compositeElement(
            $canvas,
            $layer,
            $width,
            $height,
            $this->boundedNumber($element['x'] ?? 0, -4000, 4000, 'element x position'),
            $this->boundedNumber($element['y'] ?? 0, -4000, 4000, 'element y position'),
            is_string($element['anchor'] ?? null) ? $element['anchor'] : 'top-left',
            $this->boundedNumber($element['rotation'] ?? 0, -3600, 3600, 'element rotation'),
        );
    }

    private function drawShapeGuide(RasterImage $layer, float $radiusX, float $radiusY, string $color): void
    {
        $width = $this->guideDimension($layer->width(), $radiusX);
        $height = $this->guideDimension($layer->height(), $radiusY);
        $guide = $this->painter->canvas($width, $height, true);
        $this->painter->shape($guide, 'circle', '#000000', $color, 2, [], [
            'fill_type' => 'none',
            'fill_color_2' => '#FFFFFF',
            'gradient_type' => 'linear',
            'gradient_angle' => 0.0,
            'gradient_center_x' => 50.0,
            'gradient_center_y' => 50.0,
        ]);
        $layer->insert($guide, intdiv($layer->width() - $width, 2), intdiv($layer->height() - $height, 2));
    }

    private function guideDimension(int $size, float $radius): int
    {
        $dimension = min($size, max(1, (int) round(2 * $radius + 2)));
        if (($size - $dimension) % 2 !== 0) {
            $dimension++;
        }

        return $dimension;
    }

    private function drawElementBorder(RasterImage $layer): void
    {
        $width = $layer->width();
        $height = $layer->height();
        $left = min(1, $width - 1);
        $top = min(1, $height - 1);

        $this->painter->line($layer, 0, $top, $width - 1, $top, '#000000', 2);
        $this->painter->line($layer, 0, $height - 1, $width - 1, $height - 1, '#000000', 2);
        $this->painter->line($layer, $left, 0, $left, $height - 1, '#000000', 2);
        $this->painter->line($layer, $width - 1, 0, $width - 1, $height - 1, '#000000', 2);
    }

    /**
     * @param  array<array-key, mixed>  $settings
     */
    private function drawQrCode(RasterImage $layer, array $settings, ?string $displayForeground = null, ?string $displayBackground = null): void
    {
        $value = QrCodePayload::make($settings);
        if ($value === '') {
            return;
        }

        $matrix = QrCodeMatrix::fromValue($value);
        $quietZone = 4;
        $matrixSize = $matrix->getWidth();
        $totalModules = $matrixSize + ($quietZone * 2);
        $availableSize = min($layer->width(), $layer->height());
        $moduleSize = intdiv($availableSize, $totalModules);
        throw_unless($moduleSize > 0, RuntimeException::class, 'The QR code does not fit within its element.');
        $size = $moduleSize * $totalModules;

        $color = LogicalColors::toHex($this->stringValue(array_key_exists('color', $settings) ? $settings['color'] : '#000000', 'QR code color'));
        $inverted = array_key_exists('inverted', $settings) ? $settings['inverted'] : false;
        throw_unless(in_array($inverted, [true, false, 1, 0, '1', '0'], true), RuntimeException::class, 'Invalid QR code inversion.');
        $inverted = in_array($inverted, [true, 1, '1'], true);
        $background = $displayBackground ?? ($inverted ? $color : '#FFFFFF');
        $foreground = $displayForeground ?? ($inverted ? '#FFFFFF' : $color);
        $left = intdiv($layer->width() - $size, 2);
        $top = intdiv($layer->height() - $size, 2);
        $this->painter->shape($layer, 'rectangle', $background, $background, 0, []);

        for ($y = 0; $y < $matrixSize; $y++) {
            $runStart = null;
            for ($x = 0; $x <= $matrixSize; $x++) {
                $isDark = $x < $matrixSize && $matrix->get($x, $y) === 1;
                if ($isDark && $runStart === null) {
                    $runStart = $x;
                }
                if ($isDark || $runStart === null) {
                    continue;
                }

                $x1 = $left + intdiv(($runStart + $quietZone) * $size, $totalModules);
                $x2 = $left + intdiv(($x + $quietZone) * $size, $totalModules) - 1;
                $moduleY = $y + $quietZone;
                $y1 = $top + intdiv($moduleY * $size, $totalModules);
                $y2 = $top + intdiv(($moduleY + 1) * $size, $totalModules) - 1;
                $lineHeight = $y2 - $y1 + 1;
                $this->painter->line(
                    $layer,
                    $x1,
                    $y1 + intdiv($lineHeight, 2),
                    $x2,
                    $y1 + intdiv($lineHeight, 2),
                    $foreground,
                    $lineHeight,
                );
                $runStart = null;
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $settings
     * @param  array<array-key, mixed>  $style
     */
    private function drawBarcode(RasterImage $layer, array $settings, array $style, string $background = '#FFFFFF'): void
    {
        $value = $this->stringValue($settings['value'] ?? '', 'barcode value');
        $format = $this->stringValue($settings['format'] ?? 'code128', 'barcode format');
        $modules = BarcodePattern::encode($value, $format);
        if ($modules === '') {
            return;
        }

        $showTextValue = array_key_exists('show_text', $settings) ? $settings['show_text'] : true;
        $showText = filter_var($showTextValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        throw_unless(is_bool($showText), RuntimeException::class, 'Invalid barcode text visibility.');

        $moduleWidth = intdiv($layer->width(), strlen($modules));
        throw_unless($moduleWidth > 0, RuntimeException::class, 'The barcode does not fit within its element.');

        $humanReadableValue = BarcodePattern::humanReadableValue($value, $format);
        $guardRanges = BarcodePattern::guardRanges($value, $format);
        $quietZone = $format === 'code128' ? 10 : (strlen($humanReadableValue) === 8 ? 7 : 11);
        $color = LogicalColors::toHex($this->stringValue($style['color'] ?? '#000000', 'barcode color'));
        $glyphHeight = $this->painter->bitmapText('0', $color, 1, transparent: true)->height();
        $textScale = $moduleWidth;
        $textHeight = $glyphHeight * $textScale;
        $textGap = $showText ? 2 : 0;
        $textBand = $showText ? $textHeight + 2 : 0;
        $textOffset = (int) round(($textBand - $textHeight) / 2);
        $dataBarHeight = max(0, $layer->height() - $textBand - $textGap);
        $guardBarHeight = $dataBarHeight;
        if ($guardRanges !== []) {
            $guardBarHeight = $layer->height();
            if ($showText && $textBand > 0) {
                $guardTextHeight = max(1, $textGap + $textOffset + intdiv($textHeight + 1, 2));
                $guardBarHeight = min($layer->height(), $dataBarHeight + $guardTextHeight);
            } else {
                $dataBarHeight = max(1, $guardBarHeight - max(2, intdiv($guardBarHeight, 8)));
            }
        }

        $this->painter->shape($layer, 'rectangle', $background, $background, 0, []);
        $moduleCount = strlen($modules);
        $barcodeWidth = $moduleCount * $moduleWidth;
        $left = intdiv($layer->width() - $barcodeWidth, 2);
        $runStart = null;
        for ($x = 0; $x <= $moduleCount; $x++) {
            $isBar = $x < $moduleCount && $modules[$x] === '1';
            if ($isBar && $runStart === null) {
                $runStart = $x;
            }
            if ($isBar || $runStart === null) {
                continue;
            }

            $isGuard = false;
            foreach ($guardRanges as [$guardStart, $guardEnd]) {
                if ($runStart <= $guardEnd && $x - 1 >= $guardStart) {
                    $isGuard = true;
                    break;
                }
            }
            $runHeight = $isGuard ? $guardBarHeight : $dataBarHeight;
            if ($runHeight === 0) {
                $runStart = null;

                continue;
            }
            $this->painter->line(
                $layer,
                $left + ($runStart * $moduleWidth),
                intdiv($runHeight, 2),
                $left + ($x * $moduleWidth) - 1,
                intdiv($runHeight, 2),
                $color,
                $runHeight,
            );
            $runStart = null;
        }

        if (! $showText || $textBand === 0) {
            return;
        }

        $textTop = $dataBarHeight + $textGap + $textOffset;
        if ($format === 'code128') {
            $this->drawCenteredBarcodeText($layer, $humanReadableValue, $left + ($barcodeWidth / 2), $textTop, $textScale, $color);

            return;
        }

        $codeStart = $left + ($quietZone * $moduleWidth);
        if (strlen($humanReadableValue) === 8) {
            foreach (str_split(substr($humanReadableValue, 0, 4)) as $index => $digit) {
                $center = $codeStart + ((6.5 + (7 * $index)) * $moduleWidth);
                $this->drawCenteredBarcodeText($layer, $digit, $center, $textTop, $textScale, $color);
            }
            foreach (str_split(substr($humanReadableValue, 4, 4)) as $index => $digit) {
                $center = $codeStart + ((39.5 + (7 * $index)) * $moduleWidth);
                $this->drawCenteredBarcodeText($layer, $digit, $center, $textTop, $textScale, $color);
            }

            return;
        }

        $this->drawCenteredBarcodeText(
            $layer,
            $humanReadableValue[0],
            $codeStart - (3.5 * $moduleWidth),
            $textTop,
            $textScale,
            $color,
        );
        foreach (str_split(substr($humanReadableValue, 1, 6)) as $index => $digit) {
            $center = $codeStart + ((6.5 + (7 * $index)) * $moduleWidth);
            $this->drawCenteredBarcodeText($layer, $digit, $center, $textTop, $textScale, $color);
        }
        foreach (str_split(substr($humanReadableValue, 7, 6)) as $index => $digit) {
            $center = $codeStart + ((53.5 + (7 * $index)) * $moduleWidth);
            $this->drawCenteredBarcodeText($layer, $digit, $center, $textTop, $textScale, $color);
        }
    }

    private function drawCenteredBarcodeText(
        RasterImage $layer,
        string $text,
        float $centerX,
        int $top,
        int $scale,
        string $color,
    ): void {
        if ($scale > 1) {
            $this->drawMonospaceBarcodeText($layer, $text, $centerX, $top, $scale, $color);

            return;
        }

        $bitmap = $this->painter->bitmapText($text, $color, 1, transparent: true);
        $layer->insert($bitmap, (int) round($centerX - ($bitmap->width() / 2)), $top);
    }

    private function drawMonospaceBarcodeText(
        RasterImage $layer,
        string $text,
        float $centerX,
        int $top,
        int $scale,
        string $color,
    ): void {
        $fontPath = ManagedFontCatalog::path('cousine', false, false);
        $fontSize = 10 * $scale;
        do {
            $digitBounds = $this->textBounds('0123456789', $fontPath, $fontSize);
            $bounds = $this->textBounds($text, $fontPath, $fontSize);
            if (8 * $scale >= $digitBounds['bottom'] - $digitBounds['top']
                && 8 * $scale >= $bounds['bottom'] - $bounds['top']
                && 50 * $scale >= $digitBounds['right'] - $digitBounds['left']) {
                break;
            }
            $fontSize--;
        } while ($fontSize > 1);

        $bounds = $this->textBounds($text, $fontPath, $fontSize);
        // FreeType can paint edge pixels just outside the reported text bounds.
        $mask = $this->painter->canvas(max(1, $bounds['right'] - $bounds['left']) + 2, (8 * $scale) + 2, false);
        $this->painter->text($mask, $text, 1 - $bounds['left'], 1 - $bounds['top'], $fontPath, $fontSize, '#000000');
        $left = (int) round($centerX - ($mask->width() / 2));
        // Threshold a neutral coverage mask, never the configured foreground color.
        for ($y = 0; $y < $mask->height(); $y++) {
            $runStart = null;
            for ($x = 0; $x <= $mask->width(); $x++) {
                if ($x < $mask->width() && ($mask->rgb($x, $y) & 0xFF) < 128) {
                    $runStart ??= $x;
                } elseif ($runStart !== null) {
                    $this->painter->line($layer, $left + $runStart, $top + $y - 1, $left + $x - 1, $top + $y - 1, $color);
                    $runStart = null;
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $element
     * @param  array{image: ?string, warning: ?string}|null  $resolvedImage
     */
    private function renderElement(RasterImage $canvas, array $element, CarbonImmutable $renderedAt, string $language, ?string $contentId, int $contentWidth, int $contentHeight, bool $showMissingImagePlaceholders, ?array $resolvedImage, int $originX, int $originY): void
    {
        $elementWidth = $this->boundedInteger($element['width'] ?? 160, 1, 4000, 'element width');
        $elementHeight = $this->boundedInteger($element['height'] ?? 48, 1, 4000, 'element height');
        $layer = $this->painter->canvas($elementWidth, $elementHeight, true);
        $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
        $style = is_array($element['style'] ?? null) ? $element['style'] : [];
        $type = is_string($element['type'] ?? null) ? $element['type'] : 'text';

        if (in_array($type, ContentPalette::PLACEHOLDER_TYPES, true)) {
            $this->drawPlaceholder($layer, $type, $this->stringValue($element['placeholder_color'] ?? '#000000', 'placeholder color'));
        } elseif ($type === 'shape') {
            $this->drawShape($layer, $settings);
        } elseif ($type === 'icon') {
            $this->drawIcon($layer, $settings, $style);
        } elseif ($type === 'image') {
            $this->drawImage($layer, $settings, $style, $contentId, $contentWidth, $contentHeight, $showMissingImagePlaceholders, $resolvedImage);
        } elseif ($type === 'qr') {
            $this->drawQrCode($layer, $settings);
        } elseif ($type === 'barcode') {
            $this->drawBarcode($layer, $settings, $style);
        } else {
            $this->drawText($layer, $this->elementText($type, $settings, $renderedAt, $language), $style);
        }
        $this->compositeElement(
            $canvas,
            $layer,
            $elementWidth,
            $elementHeight,
            $this->boundedNumber($element['x'] ?? 0, -4000, 4000, 'element x position'),
            $this->boundedNumber($element['y'] ?? 0, -4000, 4000, 'element y position'),
            is_string($element['anchor'] ?? null) ? $element['anchor'] : 'top-left',
            $this->boundedNumber($element['rotation'] ?? 0, -3600, 3600, 'element rotation'),
            sharp: in_array($type, ['barcode', 'qr', 'image', ...ContentPalette::PLACEHOLDER_TYPES], true),
            originX: $originX,
            originY: $originY,
        );
    }

    private function drawPlaceholder(RasterImage $layer, string $type, string $background): void
    {
        $layer->insert($this->painter->checkerboard($layer->width(), $layer->height(), $background), 0, 0);
        $title = $this->painter->bitmapText(ucfirst($type), '#FFFFFF', 2, true);
        $subtitle = $this->painter->bitmapText('(not implemented)', '#FFFFFF', 2, true);
        $width = max($title->width(), $subtitle->width()) + 4;
        $height = $title->height() + $subtitle->height() + 4;
        $text = $this->painter->canvas($width, $height, true);
        $this->painter->shape($text, 'rectangle', $background, $background, 0, []);
        $text->insert($title, intdiv($width - $title->width(), 2), 2);
        $text->insert($subtitle, intdiv($width - $subtitle->width(), 2), $title->height() + 2);
        $scale = min(1, $layer->width() / $width, $layer->height() / $height);
        if ($scale < 1) {
            $text->resizeNearest(max(1, (int) floor($width * $scale)), max(1, (int) floor($height * $scale)));
        }
        $layer->insert($text, intdiv($layer->width() - $text->width(), 2), intdiv($layer->height() - $text->height(), 2));
    }

    /**
     * @param  array<array-key, mixed>  $settings
     * @param  array<array-key, mixed>  $style
     * @param  array{image: ?string, warning: ?string}|null  $resolvedImage
     */
    private function drawImage(RasterImage $layer, array $settings, array $style, ?string $contentId, int $contentWidth, int $contentHeight, bool $showMissingImagePlaceholders, ?array $resolvedImage): void
    {
        $result = $resolvedImage ?? $this->resolveImage($settings, $contentId, $contentWidth, $contentHeight);
        $bytes = $result['image'];
        if ($result['warning'] !== null) {
            $this->imageWarnings[] = $result['warning'];
        }
        if ($bytes === null) {
            $this->missingImages = true;
            if ($showMissingImagePlaceholders) {
                $this->painter->shape($layer, 'rectangle', '#EEEEEE', '#777777', 1, []);
                $this->painter->line($layer, 0, 0, $layer->width() - 1, $layer->height() - 1, '#777777');
                $this->painter->line($layer, $layer->width() - 1, 0, 0, $layer->height() - 1, '#777777');
            }

            return;
        }

        $image = $this->painter->readBinary($bytes);
        $width = $layer->width();
        $height = $layer->height();
        $mode = $settings['mode'] ?? 'contain';
        $horizontal = match ($style['align'] ?? 'left') {
            'center' => 0.5,
            'right' => 1.0,
            default => 0.0,
        };
        $vertical = match ($style['vertical_align'] ?? 'top') {
            'middle' => 0.5,
            'bottom' => 1.0,
            default => 0.0,
        };
        if ($mode === 'fill') {
            $image->resize($width, $height);
        } elseif ($mode === 'cover' || $mode === 'crop') {
            $cropWidth = min($image->width(), max(1, (int) round($image->height() * $width / $height)));
            $cropHeight = min($image->height(), max(1, (int) round($image->width() * $height / $width)));
            $image->crop($cropWidth, $cropHeight, (int) round(($image->width() - $cropWidth) * $horizontal), (int) round(($image->height() - $cropHeight) * $vertical));
            $image->resize($width, $height);
        } elseif ($mode === 'contain' || $mode === 'fit') {
            $factor = min($width / $image->width(), $height / $image->height());
            $image->resize(max(1, (int) round($image->width() * $factor)), max(1, (int) round($image->height() * $factor)));
        } elseif ($mode !== 'none') {
            throw new RuntimeException('Invalid image display mode.');
        }
        $image = $this->binaryImage($image);
        $x = (int) round(($width - $image->width()) * $horizontal);
        $y = (int) round(($height - $image->height()) * $vertical);
        if ($x < 0 || $y < 0) {
            $image->crop(min($width, $image->width()), min($height, $image->height()), max(0, -$x), max(0, -$y));
            $x = max(0, $x);
            $y = max(0, $y);
        }
        $layer->insert($image, $x, $y);
    }

    private function binaryImage(RasterImage $image): RasterImage
    {
        $native = imagecreatefromstring($image->png());
        throw_unless($native !== false, RuntimeException::class, 'The image transparency could not be decoded.');
        if (! imageistruecolor($native)) {
            throw_unless(imagepalettetotruecolor($native), RuntimeException::class, 'The image transparency could not be converted.');
        }
        throw_unless(imagealphablending($native, false) && imagesavealpha($native, true), RuntimeException::class, 'The image transparency could not be preserved.');
        for ($y = 0; $y < $image->height(); $y++) {
            for ($x = 0; $x < $image->width(); $x++) {
                $pixel = imagecolorat($native, $x, $y);
                throw_unless(is_int($pixel), RuntimeException::class, 'The image transparency could not be read.');
                if ((($pixel >> 24) & 127) !== 127) {
                    throw_unless(imagesetpixel($native, $x, $y, $pixel & 0xFFFFFF), RuntimeException::class, 'The image transparency could not be applied.');
                }
            }
        }
        ob_start();
        $encoded = imagepng($native);
        $png = ob_get_clean();
        throw_unless($encoded && is_string($png), RuntimeException::class, 'The image transparency could not be encoded.');

        return $this->painter->readBinary($png);
    }

    /**
     * @param  array<array-key, mixed>  $settings
     * @param  array<array-key, mixed>  $style
     */
    private function drawIcon(RasterImage $layer, array $settings, array $style): void
    {
        $name = $this->stringValue($settings['icon'] ?? 'house', 'icon name');
        if ($name === 'home') {
            $name = 'house';
        }
        $size = $this->boundedInteger($style['font_size'] ?? 24, 1, 512, 'icon size');
        $color = LogicalColors::toHex($this->stringValue($style['color'] ?? '#000000', 'icon color'));
        $icon = $this->painter->icon(LucideFont::character($name), $size, $color);
        $x = match ($style['align'] ?? 'left') {
            'center' => (int) round(($layer->width() - $size) / 2),
            'right' => $layer->width() - $size,
            default => 0,
        };
        $y = match ($style['vertical_align'] ?? 'top') {
            'middle' => (int) round(($layer->height() - $size) / 2),
            'bottom' => $layer->height() - $size,
            default => 0,
        };
        $layer->insert($icon, $x, $y);
    }

    /**
     * @param  array<array-key, mixed>  $style
     */
    private function drawText(RasterImage $layer, string $text, array $style): void
    {
        if ($text === '') {
            return;
        }

        $fontFamily = is_string($style['font_family'] ?? null) ? $style['font_family'] : 'lato';
        $bold = filter_var($style['bold'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        $italic = filter_var($style['italic'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        $fontPath = ManagedFontCatalog::path($fontFamily, $bold, $italic);
        $fontSize = $this->boundedInteger($style['font_size'] ?? 24, 1, 512, 'font size');
        $lineSpacing = $this->boundedInteger($style['line_spacing'] ?? 0, 0, 100, 'line spacing');
        $characterSpacing = $this->boundedNumber($style['character_spacing'] ?? 0, -20, 100, 'character spacing');
        $wrap = filter_var($style['wrap'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        $maxLines = isset($style['max_lines'])
            ? $this->boundedInteger($style['max_lines'], 1, 100, 'maximum line count')
            : null;
        $lines = $this->wrapText($text, $layer->width(), $fontPath, $fontSize, $characterSpacing, $wrap);
        if ($maxLines !== null) {
            $lines = array_slice($lines, 0, $maxLines);
        }

        $verticalAlign = is_string($style['vertical_align'] ?? null) ? $style['vertical_align'] : 'top';
        $horizontalAlign = is_string($style['align'] ?? null) ? $style['align'] : 'left';
        $underline = filter_var($style['underline'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        $probe = $this->textBounds('Ag', $fontPath, $fontSize);
        $ascent = max(0, -$probe['top']);
        $descent = max(0, $probe['bottom']);
        $lineHeight = $fontSize + $lineSpacing;
        $blockHeight = $ascent + $descent + (max(0, count($lines) - 1) * $lineHeight);
        $top = match ($verticalAlign) {
            'middle' => ($layer->height() - $blockHeight) / 2,
            'bottom' => $layer->height() - $blockHeight,
            default => 0,
        };
        $color = $this->stringValue($style['color'] ?? '#000000', 'text color');

        foreach ($lines as $index => $line) {
            $lineWidth = $this->textWidth($line, $fontPath, $fontSize, $characterSpacing);
            $x = match ($horizontalAlign) {
                'center' => ($layer->width() - $lineWidth) / 2,
                'right' => $layer->width() - $lineWidth,
                default => 0,
            };
            $baseline = (int) round($top + $ascent + ($index * $lineHeight));
            $this->drawTextLine($layer, $line, $x, $baseline, $fontPath, $fontSize, $characterSpacing, $color, $underline);
        }
    }

    /**
     * @return array<int, string>
     */
    private function wrapText(
        string $text,
        int $maxWidth,
        string $fontPath,
        int $fontSize,
        float $characterSpacing,
        bool $wrap,
    ): array {
        $paragraphs = preg_split('/\R/u', $text);
        throw_unless(is_array($paragraphs), RuntimeException::class, 'Text contains invalid UTF-8 data.');

        $lines = [];
        foreach ($paragraphs as $paragraph) {
            if (! $wrap) {
                $lines[] = $paragraph;

                continue;
            }

            $words = preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY);
            throw_unless(is_array($words), RuntimeException::class, 'Text contains invalid UTF-8 data.');
            if ($words === []) {
                $lines[] = '';

                continue;
            }

            $line = '';
            foreach ($words as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;
                if ($line === '' || $this->textWidth($candidate, $fontPath, $fontSize, $characterSpacing) <= $maxWidth) {
                    if ($this->textWidth($candidate, $fontPath, $fontSize, $characterSpacing) <= $maxWidth) {
                        $line = $candidate;

                        continue;
                    }
                } else {
                    $lines[] = $line;
                    $line = '';
                }

                $chunks = $this->splitLongWord($word, $maxWidth, $fontPath, $fontSize, $characterSpacing);
                foreach (array_slice($chunks, 0, -1) as $chunk) {
                    $lines[] = $chunk;
                }
                $line = end($chunks) ?: '';
            }

            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines === [] ? [''] : $lines;
    }

    /**
     * @return array<int, string>
     */
    private function splitLongWord(string $word, int $maxWidth, string $fontPath, int $fontSize, float $characterSpacing): array
    {
        $characters = $this->graphemes($word);

        $chunks = [];
        $chunk = '';
        foreach ($characters as $character) {
            $candidate = $chunk.$character;
            if ($chunk !== '' && $this->textWidth($candidate, $fontPath, $fontSize, $characterSpacing) > $maxWidth) {
                $chunks[] = $chunk;
                $chunk = $character;
            } else {
                $chunk = $candidate;
            }
        }

        if ($chunk !== '') {
            $chunks[] = $chunk;
        }

        return $chunks === [] ? [''] : $chunks;
    }

    private function textWidth(string $text, string $fontPath, int $fontSize, float $characterSpacing): float
    {
        $characters = $this->graphemes($text);
        if ($characters === []) {
            return 0;
        }

        $width = 0.0;
        foreach ($characters as $character) {
            $bounds = $this->textBounds($character, $fontPath, $fontSize);
            $width += $bounds['right'] - $bounds['left'];
        }

        return $width + (max(0, count($characters) - 1) * $characterSpacing);
    }

    private function drawTextLine(
        RasterImage $image,
        string $text,
        float $x,
        int $baseline,
        string $fontPath,
        int $fontSize,
        float $characterSpacing,
        string $color,
        bool $underline,
    ): void {
        $characters = $this->graphemes($text);
        $startX = $x;

        foreach ($characters as $character) {
            $bounds = $this->textBounds($character, $fontPath, $fontSize);
            $this->painter->text(
                $image,
                $character,
                (int) round($x - $bounds['left']),
                $baseline,
                $fontPath,
                $fontSize,
                $color,
            );
            $x += ($bounds['right'] - $bounds['left']) + $characterSpacing;
        }

        $endX = $x - $characterSpacing;
        if ($underline && $characters !== [] && $endX > $startX) {
            $descent = max(0, $this->textBounds('g', $fontPath, $fontSize)['bottom']);
            $underlineY = $baseline + $descent + 1;
            $this->painter->line($image, (int) round($startX), $underlineY, (int) round($endX), $underlineY, $color);
        }
    }

    /** @return array{left: int, right: int, top: int, bottom: int} */
    private function textBounds(string $text, string $fontPath, int $fontSize): array
    {
        $key = $fontPath."\0".$fontSize."\0".$text;
        if (isset($this->textBoundsCache[$key])) {
            return $this->textBoundsCache[$key];
        }

        $bounds = $this->painter->textBounds($text, $fontPath, $fontSize);
        if (count($this->textBoundsCache) < 4096) {
            $this->textBoundsCache[$key] = $bounds;
        }

        return $bounds;
    }

    /**
     * @return array<int, string>
     */
    private function graphemes(string $text): array
    {
        $count = preg_match_all('/\X/u', $text, $matches);
        throw_unless($count !== false, RuntimeException::class, 'Text contains invalid UTF-8 data.');

        return $matches[0];
    }

    /**
     * @param  array<array-key, mixed>  $settings
     */
    private function elementText(string $type, array $settings, CarbonImmutable $renderedAt, string $language): string
    {
        return match ($type) {
            'text' => $this->stringValue($settings['text'] ?? '', 'text content'),
            'datetime' => $this->dateTimeElementText($settings, $renderedAt, $language),
            default => ucfirst($type),
        };
    }

    /**
     * @param  array<array-key, mixed>  $settings
     */
    private function elementLanguage(array $settings, string $contentLanguage): string
    {
        if ($contentLanguage !== 'individual') {
            return $contentLanguage;
        }

        $language = $this->stringValue($settings['language'] ?? 'en', 'element language');
        throw_unless(in_array($language, ['en', 'de'], true), RuntimeException::class, 'Invalid element language in content layout.');

        return $language;
    }

    /**
     * @param  array<array-key, mixed>  $settings
     */
    private function dateTimeText(array $settings, CarbonImmutable $renderedAt, string $language): string
    {
        $value = $this->stringValue($settings['date_time_value'] ?? $settings['format'] ?? 'date', 'date/time value');
        throw_unless(array_key_exists($value, DateTimeFormats::FORMATS), RuntimeException::class, 'Invalid date/time value in content layout.');
        $format = $this->stringValue($settings['date_time_format'] ?? DateTimeFormats::FORMATS[$value][0], 'date/time format');
        throw_unless($format !== '' && ($value === 'custom' || in_array($format, DateTimeFormats::allowedFormats($value), true)), RuntimeException::class, 'Invalid date/time format in content layout.');

        $prefix = $this->stringValue($settings['prefix'] ?? '', 'date prefix');
        if (! isset($settings['date_time_value']) && trim($prefix) !== '') {
            $prefix = trim($prefix).' ';
        }

        return $prefix
            .DateTimeFormats::format($renderedAt, $format, $language)
            .$this->stringValue($settings['suffix'] ?? '', 'date suffix');
    }

    /**
     * @param  array<array-key, mixed>  $settings
     */
    private function drawShape(RasterImage $layer, array $settings): void
    {
        $width = $layer->width();
        $height = $layer->height();
        $strokeWidth = $this->boundedInteger($settings['stroke_width'] ?? 1, 0, 100, 'shape stroke width');
        $stroke = $strokeWidth === 0 ? '#000000' : $this->stringValue($settings['stroke_color'] ?? '#000000', 'shape stroke color');
        $shape = $this->stringValue($settings['shape'] ?? 'rectangle', 'shape');
        throw_unless(in_array($shape, ['line', 'rectangle', 'circle', 'polygon', 'star'], true), RuntimeException::class, 'Invalid shape in content layout.');

        $corners = in_array($shape, ['polygon', 'star'], true)
            ? $this->boundedInteger($settings['corners'] ?? 5, 3, 100, 'shape corners') : 5;
        $ratio = $shape === 'star'
            ? $this->boundedNumber($settings['inner_radius_ratio'] ?? 0.45, 0.01, 0.99, 'star radius ratio') : 0.45;
        $points = in_array($shape, ['polygon', 'star'], true)
            ? $this->polygonPoints($width, $height, $shape === 'star' ? $corners * 2 : $corners, $shape === 'star', $ratio)
            : [];

        $fillType = $shape === 'line' ? 'none' : $this->stringValue($settings['fill_type'] ?? 'solid', 'shape fill type');
        throw_unless(in_array($fillType, ['none', 'solid', 'gradient'], true), RuntimeException::class, 'Invalid shape fill type in content layout.');
        $fill = $fillType === 'none' ? '#000000' : $this->stringValue($settings['fill_color'] ?? '#000000', 'shape fill color');
        $gradientType = $fillType === 'gradient' ? $this->stringValue($settings['gradient_type'] ?? 'linear', 'gradient type') : 'linear';
        throw_unless(in_array($gradientType, ['linear', 'radial'], true), RuntimeException::class, 'Invalid gradient type in content layout.');

        $this->painter->shape($layer, $shape, $fill, $stroke, $strokeWidth, $points, [
            'fill_type' => $fillType,
            'fill_color_2' => $fillType === 'gradient' ? $this->stringValue($settings['fill_color_2'] ?? '#FFFFFF', 'second shape fill color') : '#FFFFFF',
            'gradient_type' => $gradientType,
            'gradient_angle' => $fillType === 'gradient' && $gradientType === 'linear' ? $this->boundedNumber($settings['gradient_angle'] ?? 0, -360, 360, 'gradient angle') : 0,
            'gradient_center_x' => $fillType === 'gradient' && $gradientType === 'radial' ? $this->boundedNumber($settings['gradient_center_x'] ?? 50, 0, 100, 'gradient center x') : 50,
            'gradient_center_y' => $fillType === 'gradient' && $gradientType === 'radial' ? $this->boundedNumber($settings['gradient_center_y'] ?? 50, 0, 100, 'gradient center y') : 50,
        ]);
    }

    /**
     * @return array<int, int>
     */
    private function polygonPoints(int $width, int $height, int $count, bool $star, float $ratio): array
    {
        $points = [];
        $centerX = ($width - 1) / 2;
        $centerY = ($height - 1) / 2;
        $radiusX = max(0, ($width - 1) / 2);
        $radiusY = max(0, ($height - 1) / 2);

        for ($index = 0; $index < $count; $index++) {
            $angle = (-M_PI / 2) + (($index * 2 * M_PI) / $count);
            $radiusFactor = $star && $index % 2 === 1 ? $ratio : 1.0;
            $points[] = (int) round($centerX + (cos($angle) * $radiusX * $radiusFactor));
            $points[] = (int) round($centerY + (sin($angle) * $radiusY * $radiusFactor));
        }

        return $points;
    }

    private function compositeElement(
        RasterImage $canvas,
        RasterImage $layer,
        int $width,
        int $height,
        float $x,
        float $y,
        string $anchor,
        float $rotation,
        bool $sharp = false,
        int $originX = 0,
        int $originY = 0,
    ): void {
        [$anchorX, $anchorY] = self::ANCHORS[$anchor] ?? self::ANCHORS['top-left'];
        $normalizedRotation = fmod($rotation, 360);
        if ($normalizedRotation === 0.0) {
            $left = $x - ($width * $anchorX);
            $top = $y - ($height * $anchorY);
        } else {
            if ($sharp) {
                $layer->rotateNearest($normalizedRotation, '#00000000');
            } else {
                $layer->rotate($normalizedRotation, '#00000000');
            }
            $radians = deg2rad($normalizedRotation);
            $relativeX = ($width * $anchorX) - ($width / 2);
            $relativeY = ($height * $anchorY) - ($height / 2);
            $rotatedAnchorX = (cos($radians) * $relativeX) - (sin($radians) * $relativeY);
            $rotatedAnchorY = (sin($radians) * $relativeX) + (cos($radians) * $relativeY);
            $left = $x - ($layer->width() / 2) - $rotatedAnchorX;
            $top = $y - ($layer->height() / 2) - $rotatedAnchorY;
        }

        $canvas->insert($layer, (int) round($left) - $originX, (int) round($top) - $originY);
    }

    private function boundedInteger(mixed $value, int $minimum, int $maximum, string $label): int
    {
        throw_if(! is_numeric($value) || (int) $value < $minimum || (int) $value > $maximum || (float) $value !== (float) (int) $value, RuntimeException::class, 'Invalid '.$label.' in content layout.');

        return (int) $value;
    }

    private function boundedNumber(mixed $value, float $minimum, float $maximum, string $label): float
    {
        throw_if(! is_numeric($value) || ! is_finite((float) $value) || (float) $value < $minimum || (float) $value > $maximum, RuntimeException::class, 'Invalid '.$label.' in content layout.');

        return (float) $value;
    }

    private function stringValue(mixed $value, string $label): string
    {
        throw_unless(is_string($value), RuntimeException::class, 'Invalid '.$label.' in content layout.');

        return $value;
    }
}
