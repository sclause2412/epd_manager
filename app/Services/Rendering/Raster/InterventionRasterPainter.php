<?php

declare(strict_types=1);

namespace App\Services\Rendering\Raster;

use App\Services\Fonts\LucideFont;
use App\Support\LogicalColors;
use Intervention\Image\Alignment;
use Intervention\Image\Format;
use Intervention\Image\Geometry\Factories\PolygonFactory;
use Intervention\Image\Geometry\Factories\RectangleFactory;
use Intervention\Image\Interfaces\ExceptionInterface;
use Intervention\Image\Interfaces\FontProcessorInterface;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Interfaces\ImageManagerInterface;
use Intervention\Image\Typography\Font;
use RuntimeException;

final class InterventionRasterPainter implements RasterPainter
{
    private ?FontProcessorInterface $fontProcessor = null;

    public function __construct(private readonly ImageManagerInterface $images) {}

    public function canvas(int $width, int $height, bool $transparent): RasterImage
    {
        $image = $this->images->createImage($width, $height);
        if (! $transparent) {
            $image->fill('#ffffff');
        }

        return new InterventionRasterImage($image);
    }

    public function checkerboard(int $width, int $height, string $color): RasterImage
    {
        $tileWidth = min(2, $width);
        $tileHeight = min(2, $height);
        $image = $this->images->createImage($tileWidth, $tileHeight)->fill('#FFFFFF');
        $color = LogicalColors::toHex($color);
        $image->drawPixel(0, 0, $color);
        if ($tileWidth === 2 && $tileHeight === 2) {
            $image->drawPixel(1, 1, $color);
        }

        while ($tileWidth < $width || $tileHeight < $height) {
            $nextWidth = min($width, $tileWidth * 2);
            $nextHeight = min($height, $tileHeight * 2);
            $expanded = $this->images->createImage($nextWidth, $nextHeight);
            $expanded->insert($image);
            if ($nextWidth > $tileWidth) {
                $expanded->insert($image, $tileWidth);
            }
            if ($nextHeight > $tileHeight) {
                $expanded->insert($image, 0, $tileHeight);
            }
            if ($nextWidth > $tileWidth && $nextHeight > $tileHeight) {
                $expanded->insert($image, $tileWidth, $tileHeight);
            }
            $image = $expanded;
            $tileWidth = $nextWidth;
            $tileHeight = $nextHeight;
        }

        return new InterventionRasterImage($image);
    }

    public function readPng(string $path): RasterImage
    {
        $image = $this->images->decodePath($path);
        throw_unless($image->origin()->format() === Format::PNG, RuntimeException::class, 'The raster image is not a PNG.');

        return new InterventionRasterImage($image);
    }

    public function readBinary(string $bytes): RasterImage
    {
        return new InterventionRasterImage($this->images->decodeBinary($bytes));
    }

    public function inspectImage(string $bytes): array
    {
        // PHP's standard metadata parser checks dimensions before the driver allocates pixels.
        $info = @getimagesizefromstring($bytes);
        $type = is_array($info) ? match ($info[2]) {
            IMAGETYPE_GIF => 'gif',
            IMAGETYPE_JPEG => 'jpeg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_BMP => 'bmp',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_AVIF => 'avif',
            default => null,
        } : null;
        throw_unless(is_array($info) && $type !== null, RuntimeException::class, 'The file is not a supported image. Use a direct image URL, not a web page.');

        return ['width' => $info[0], 'height' => $info[1], 'type' => $type];
    }

    public function normalizeImage(string $bytes, int $width, int $height): string
    {
        try {
            $image = $this->images->decodeBinary($bytes);
            throw_if($image->isAnimated(), RuntimeException::class, 'Animated images are not supported.');
            $factor = min(1, max($width / $image->width(), $height / $image->height()));
            if ($factor < 1) {
                $image->resize(max(1, (int) round($image->width() * $factor)), max(1, (int) round($image->height() * $factor)));
            }

            $image->removeProfile();

            return (string) $image->encodeUsingFormat(Format::PNG, strip: true);
        } catch (ExceptionInterface $exception) {
            throw new RuntimeException('The image could not be decoded.', previous: $exception);
        }
    }

    public function icon(string $character, int $size, string $color): RasterImage
    {
        throw_if($size < 1 || $size > 512, RuntimeException::class, 'Invalid Lucide icon size.');
        $image = imagecreatetruecolor($size, $size);
        throw_unless($image !== false, RuntimeException::class, 'Could not create the Lucide icon image.');
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, 0x7F000000);
        imagealphablending($image, true);
        $paint = (int) hexdec(substr(LogicalColors::toHex($color), 1));
        // FreeType sizes are in points at 96 DPI, while icon sizes are in pixels.
        $result = imagettftext($image, $size * 0.75, 0, 0, $size, $paint, LucideFont::path(), $character);
        throw_if($result === false, RuntimeException::class, 'Could not render the Lucide icon font.');

        return new InterventionRasterImage($this->images->decode($image));
    }

    public function line(RasterImage $image, int $x1, int $y1, int $x2, int $y2, string $color, int $width = 1): void
    {
        $canvas = $this->image($image);
        $color = LogicalColors::toHex($color);
        $dx = abs($x2 - $x1);
        $dy = abs($y2 - $y1);
        $horizontal = $dx >= $dy;
        if (($horizontal && $x1 > $x2) || (! $horizontal && $y1 > $y2)) {
            [$x1, $x2] = [$x2, $x1];
            [$y1, $y2] = [$y2, $y1];
        }
        $major = max($dx, $dy);
        $minor = min($dx, $dy);
        $thickness = $major === 0 ? $width : max(1, (int) ($width * hypot($dx, $dy) / $major));
        if ($minor === 0) {
            $left = max(0, $horizontal ? $x1 : $x1 - intdiv($thickness, 2));
            $top = max(0, $horizontal ? $y1 - intdiv($thickness, 2) : $y1);
            $right = min($image->width() - 1, $horizontal ? $x2 : $x1 - intdiv($thickness, 2) + $thickness - 1);
            $bottom = min($image->height() - 1, $horizontal ? $y1 - intdiv($thickness, 2) + $thickness - 1 : $y2);
            if ($left <= $right && $top <= $bottom) {
                if ($left === $right && $top === $bottom) {
                    $canvas->drawPixel($left, $top, $color);
                } else {
                    $canvas->drawRectangle(function (RectangleFactory $rectangle) use ($left, $top, $right, $bottom, $color): void {
                        $rectangle->at($left, $top)->size($right - $left, $bottom - $top)->background($color);
                    });
                }
            }

            return;
        }
        $minorPosition = $horizontal ? $y1 : $x1;
        $minorStep = ($horizontal ? $y2 - $y1 : $x2 - $x1) >= 0 ? 1 : -1;
        $error = 2 * $minor - $major;

        for ($step = 0; $step <= $major; $step++) {
            $majorPosition = ($horizontal ? $x1 : $y1) + $step;
            $start = $minorPosition - intdiv($thickness, 2);
            $end = $start + $thickness - 1;
            $left = max(0, $horizontal ? $majorPosition : $start);
            $top = max(0, $horizontal ? $start : $majorPosition);
            $right = min($image->width() - 1, $horizontal ? $majorPosition : $end);
            $bottom = min($image->height() - 1, $horizontal ? $end : $majorPosition);
            if ($left <= $right && $top <= $bottom) {
                if ($left === $right && $top === $bottom) {
                    $canvas->drawPixel($left, $top, $color);
                } else {
                    $canvas->drawRectangle(function (RectangleFactory $rectangle) use ($left, $top, $right, $bottom, $color): void {
                        $rectangle->at($left, $top)->size($right - $left, $bottom - $top)->background($color);
                    });
                }
            }
            if ($error >= 0 && $step < $major) {
                $minorPosition += $minorStep;
                $error -= 2 * $major;
            }
            $error += 2 * $minor;
        }
    }

    /**
     * @param  array<int, int>  $points
     * @param  array{}|array{fill_type: string, fill_color_2: string, gradient_type: string, gradient_angle: float, gradient_center_x: float, gradient_center_y: float}  $options
     */
    public function shape(RasterImage $image, string $shape, string $fill, string $stroke, int $strokeWidth, array $points, array $options = []): void
    {
        $fill = LogicalColors::toHex($fill);
        $stroke = LogicalColors::toHex($stroke);

        if ($shape === 'line') {
            if ($strokeWidth > 0) {
                $this->boundedShapeLine($image, $stroke, $strokeWidth);
            }

            return;
        }

        if ($options === []) {
            $options = [
                'fill_type' => 'solid', 'fill_color_2' => '#FFFFFF', 'gradient_type' => 'linear',
                'gradient_angle' => 0.0, 'gradient_center_x' => 50.0, 'gradient_center_y' => 50.0,
            ];
        }
        if ($shape === 'rectangle' && $strokeWidth === 0 && $options['fill_type'] === 'solid') {
            $this->image($image)->drawRectangle(function (RectangleFactory $rectangle) use ($image, $fill): void {
                $rectangle->at(0, 0)->size($image->width() - 1, $image->height() - 1)->background($fill);
            });

            return;
        }
        $this->styledShape($image, $shape, $fill, $stroke, $strokeWidth, $points, $options);
    }

    public function text(RasterImage $image, string $text, int $x, int $baseline, string $fontPath, int $fontSize, string $color): void
    {
        $canvas = $this->image($image);
        $font = $this->font($fontPath, $fontSize);
        $font->setColor(LogicalColors::toHex($color));
        $font->setAlignmentVertical(Alignment::TOP);
        $capHeight = $canvas->driver()->fontProcessor()->capHeight($font);
        $canvas->text($text, $x, $baseline - $capHeight, $font);
    }

    public function bitmapText(string $text, string $color, int $font = 5, bool $transparent = false): RasterImage
    {
        throw_if($text === '', RuntimeException::class, 'Bitmap text must not be empty.');
        throw_if($font < 1 || $font > 5, RuntimeException::class, 'Select a supported bitmap font.');
        $image = $this->canvas(imagefontwidth($font) * strlen($text), imagefontheight($font), $transparent);
        $fontSettings = new Font(size: $font, color: LogicalColors::toHex($color));
        $fontSettings->setAlignmentVertical(Alignment::TOP);
        $this->image($image)->text($text, 0, 0, $fontSettings);

        return $image;
    }

    public function textBounds(string $text, string $fontPath, int $fontSize): array
    {
        $box = $this->fontProcessor()->boxSize($text, $this->font($fontPath, $fontSize));

        return [
            'left' => $box->pivot()->x(),
            'right' => $box->pivot()->x() + $box->width(),
            'top' => $box->pivot()->y(),
            'bottom' => $box->pivot()->y() + $box->height(),
        ];
    }

    private function boundedShapeLine(RasterImage $image, string $color, int $width): void
    {
        $width = min($width, $image->width(), $image->height());
        $inset = ($width - 1) / 2;
        $this->roundSegment($image, $inset, $inset, $image->width() - 1 - $inset, $image->height() - 1 - $inset, $color, $width);
    }

    private function roundSegment(RasterImage $image, float $x1, float $y1, float $x2, float $y2, string $color, int $width): void
    {
        if ($width === 1) {
            $this->line($image, (int) round($x1), (int) round($y1), (int) round($x2), (int) round($y2), $color);

            return;
        }

        $canvas = $this->image($image);
        $radius = $width / 2;
        $length = hypot($x2 - $x1, $y2 - $y1);
        $vertices = [];
        if ($length > 0) {
            $normalX = -($y2 - $y1) / $length * $radius;
            $normalY = ($x2 - $x1) / $length * $radius;
            $vertices = [
                [$x1 + $normalX, $y1 + $normalY],
                [$x2 + $normalX, $y2 + $normalY],
                [$x2 - $normalX, $y2 - $normalY],
                [$x1 - $normalX, $y1 - $normalY],
            ];
        }

        $top = max(0, (int) ceil(min($y1, $y2) - $radius));
        $bottom = min($image->height() - 1, (int) floor(max($y1, $y2) + $radius));
        for ($y = $top; $y <= $bottom; $y++) {
            $intersections = [];
            foreach ([[$x1, $y1], [$x2, $y2]] as [$centerX, $centerY]) {
                if (abs($y - $centerY) < $radius) {
                    $halfSpan = sqrt($radius ** 2 - ($y - $centerY) ** 2);
                    $intersections[] = $centerX - $halfSpan;
                    $intersections[] = $centerX + $halfSpan;
                }
            }
            foreach ($vertices as $index => [$ax, $ay]) {
                [$bx, $by] = $vertices[($index + 1) % 4];
                if ($y < min($ay, $by) || $y > max($ay, $by)) {
                    continue;
                }
                if ($ay === $by) {
                    $intersections[] = $ax;
                    $intersections[] = $bx;
                } else {
                    $intersections[] = $ax + ($y - $ay) * ($bx - $ax) / ($by - $ay);
                }
            }
            if ($intersections === []) {
                continue;
            }
            $left = max(0, (int) ceil(min($intersections) + 0.000001));
            $right = min($image->width() - 1, (int) floor(max($intersections) - 0.000001));
            if ($left <= $right) {
                $canvas->drawRectangle(function (RectangleFactory $rectangle) use ($left, $right, $y, $color): void {
                    $rectangle->at($left, $y)->size($right - $left, 0)->background($color);
                });
            }
        }
    }

    /**
     * @param  array<int, int>  $points
     * @param  array{fill_type: string, fill_color_2: string, gradient_type: string, gradient_angle: float, gradient_center_x: float, gradient_center_y: float}  $options
     */
    private function paintPolygon(RasterImage $image, array $points, string $fill, string $stroke, int $strokeWidth, array $options): void
    {
        $mask = $this->canvas($image->width(), $image->height(), false);
        $border = $this->canvas($image->width(), $image->height(), false);
        $strokeWidth = min($strokeWidth, $image->width(), $image->height());
        $inset = max(0, ($strokeWidth - 1) / 2);
        $vertices = [];
        foreach (array_chunk($points, 2) as $point) {
            throw_if(count($point) !== 2, RuntimeException::class, 'Invalid raster polygon.');
            $vertices[] = [
                $image->width() > 1 ? $inset + $point[0] * ($image->width() - 1 - 2 * $inset) / ($image->width() - 1) : 0.0,
                $image->height() > 1 ? $inset + $point[1] * ($image->height() - 1 - 2 * $inset) / ($image->height() - 1) : 0.0,
            ];
        }
        $this->image($mask)->drawPolygon(function (PolygonFactory $polygon) use ($vertices): void {
            foreach ($vertices as [$x, $y]) {
                $polygon->point((int) round($x), (int) round($y));
            }
            $polygon->background('#000000');
        });
        $count = count($vertices);
        if ($strokeWidth > 0) {
            foreach ($vertices as $index => [$x, $y]) {
                [$nextX, $nextY] = $vertices[($index + 1) % $count];
                $this->roundSegment($border, $x, $y, $nextX, $nextY, '#000000', $strokeWidth);
            }
        }
        $this->paintMaskedShape($image, $mask, $border, $fill, $stroke, $options);
    }

    /**
     * @param  array{fill_type: string, fill_color_2: string, gradient_type: string, gradient_angle: float, gradient_center_x: float, gradient_center_y: float}  $options
     */
    private function paintEllipse(RasterImage $image, string $fill, string $stroke, int $strokeWidth, array $options): void
    {
        $mask = $this->canvas($image->width(), $image->height(), false);
        $border = $this->canvas($image->width(), $image->height(), false);
        $maskCanvas = $this->image($mask);
        $borderCanvas = $this->image($border);
        for ($y = 0; $y < $image->height(); $y++) {
            $outer = $this->ellipseSpan($image->width(), $image->height(), $y, 0);
            if ($outer === null) {
                continue;
            }
            $maskCanvas->drawRectangle(function (RectangleFactory $rectangle) use ($outer, $y): void {
                $rectangle->at($outer[0], $y)->size($outer[1] - $outer[0], 0)->background('#000000');
            });
            if ($strokeWidth === 0) {
                continue;
            }
            $borderCanvas->drawRectangle(function (RectangleFactory $rectangle) use ($outer, $y): void {
                $rectangle->at($outer[0], $y)->size($outer[1] - $outer[0], 0)->background('#000000');
            });
            $inner = $this->ellipseSpan($image->width(), $image->height(), $y, $strokeWidth);
            if ($inner !== null) {
                $borderCanvas->drawRectangle(function (RectangleFactory $rectangle) use ($inner, $y): void {
                    $rectangle->at($inner[0], $y)->size($inner[1] - $inner[0], 0)->background('#FFFFFF');
                });
            }
        }
        $this->paintMaskedShape($image, $mask, $border, $fill, $stroke, $options);
    }

    /** @return array{int, int}|null */
    private function ellipseSpan(int $width, int $height, int $y, int $inset): ?array
    {
        $radiusX = $width / 2 - $inset;
        $radiusY = $height / 2 - $inset;
        $offsetY = $y + 0.5 - $height / 2;
        if ($radiusX <= 0 || $radiusY <= 0 || abs($offsetY) > $radiusY) {
            return null;
        }
        $halfSpan = $radiusX * sqrt(max(0, 1 - ($offsetY / $radiusY) ** 2));
        $left = max(0, (int) ceil($width / 2 - $halfSpan - 0.5));
        $right = min($width - 1, (int) floor($width / 2 + $halfSpan - 0.5));

        return $left <= $right ? [$left, $right] : null;
    }

    /**
     * @param  array{fill_type: string, fill_color_2: string, gradient_type: string, gradient_angle: float, gradient_center_x: float, gradient_center_y: float}  $options
     */
    private function paintMaskedShape(RasterImage $image, RasterImage $mask, RasterImage $border, string $fill, string $stroke, array $options): void
    {
        $canvas = $this->image($image);
        $gradient = $options['fill_type'] === 'gradient' ? $this->gradient($image->width(), $image->height(), $fill, $options) : null;
        for ($y = 0; $y < $image->height(); $y++) {
            $runColor = null;
            $runStart = 0;
            for ($x = 0; $x <= $image->width(); $x++) {
                $color = null;
                if ($x < $image->width()) {
                    if ($border->rgb($x, $y) === 0) {
                        $color = $stroke;
                    } elseif ($mask->rgb($x, $y) === 0) {
                        if ($gradient !== null) {
                            $color = $this->gradientColor($x, $y, $gradient);
                        } elseif ($options['fill_type'] === 'solid') {
                            $color = $fill;
                        }
                    }
                }
                if ($color !== $runColor) {
                    if ($runColor !== null) {
                        $canvas->drawRectangle(function (RectangleFactory $rectangle) use ($runStart, $x, $y, $runColor): void {
                            $rectangle->at($runStart, $y)->size($x - $runStart - 1, 0)->background($runColor);
                        });
                    }
                    $runStart = $x;
                    $runColor = $color;
                }
            }
        }
    }

    /**
     * @param  array{fill_color_2: string, gradient_type: string, gradient_angle: float, gradient_center_x: float, gradient_center_y: float}  $options
     * @return array{start: array{int, int, int}, end: array{int, int, int}, radial: bool, dx: float, dy: float, minimum: float, extent: float, center_x: float, center_y: float, radius: float}
     */
    private function gradient(int $width, int $height, string $fill, array $options): array
    {
        $angle = deg2rad($options['gradient_angle']);
        $dx = cos($angle);
        $dy = sin($angle);
        $corners = [0.0, ($width - 1) * $dx, ($height - 1) * $dy, ($width - 1) * $dx + ($height - 1) * $dy];
        $centerX = ($width - 1) * $options['gradient_center_x'] / 100;
        $centerY = ($height - 1) * $options['gradient_center_y'] / 100;

        return [
            'start' => LogicalColors::toRgb($fill),
            'end' => LogicalColors::toRgb($options['fill_color_2']),
            'radial' => $options['gradient_type'] === 'radial',
            'dx' => $dx, 'dy' => $dy, 'minimum' => min($corners), 'extent' => max($corners) - min($corners),
            'center_x' => $centerX, 'center_y' => $centerY,
            'radius' => max(hypot($centerX, $centerY), hypot($width - 1 - $centerX, $centerY), hypot($centerX, $height - 1 - $centerY), hypot($width - 1 - $centerX, $height - 1 - $centerY)),
        ];
    }

    /**
     * @param  array{start: array{int, int, int}, end: array{int, int, int}, radial: bool, dx: float, dy: float, minimum: float, extent: float, center_x: float, center_y: float, radius: float}  $gradient
     */
    private function gradientColor(int $x, int $y, array $gradient): string
    {
        $amount = $gradient['radial']
            ? ($gradient['radius'] > 0 ? hypot($x - $gradient['center_x'], $y - $gradient['center_y']) / $gradient['radius'] : 0)
            : ($gradient['extent'] > 0 ? ($x * $gradient['dx'] + $y * $gradient['dy'] - $gradient['minimum']) / $gradient['extent'] : 0);

        return sprintf('#%02X%02X%02X',
            (int) round($gradient['start'][0] + ($gradient['end'][0] - $gradient['start'][0]) * $amount),
            (int) round($gradient['start'][1] + ($gradient['end'][1] - $gradient['start'][1]) * $amount),
            (int) round($gradient['start'][2] + ($gradient['end'][2] - $gradient['start'][2]) * $amount),
        );
    }

    /**
     * @param  array<int, int>  $points
     * @param  array{fill_type: string, fill_color_2: string, gradient_type: string, gradient_angle: float, gradient_center_x: float, gradient_center_y: float}  $options
     */
    private function styledShape(RasterImage $image, string $shape, string $fill, string $stroke, int $strokeWidth, array $points, array $options): void
    {
        $width = $image->width();
        $height = $image->height();

        if ($shape === 'circle') {
            $this->paintEllipse($image, $fill, $stroke, $strokeWidth, $options);

            return;
        }

        if (in_array($shape, ['rectangle', 'polygon', 'star'], true)) {
            if ($shape === 'rectangle') {
                $points = [0, 0, $width - 1, 0, $width - 1, $height - 1, 0, $height - 1];
            }
            $this->paintPolygon($image, $points, $fill, $stroke, $strokeWidth, $options);

            return;
        }

        throw new RuntimeException('Invalid raster shape.');
    }

    private function font(string $path, int $size): Font
    {
        $font = new Font;
        $font->setFilepath($path);
        // Preserve the original FreeType point size across the Intervention font API.
        $font->setSize($size / $this->fontProcessor()->nativeFontSize(new Font(size: 1)));

        return $font;
    }

    private function fontProcessor(): FontProcessorInterface
    {
        return $this->fontProcessor ??= $this->images->createImage(1, 1)->driver()->fontProcessor();
    }

    private function image(RasterImage $image): ImageInterface
    {
        throw_unless($image instanceof InterventionRasterImage, RuntimeException::class, 'The raster painter requires an Intervention image.');

        return $image->image();
    }
}
