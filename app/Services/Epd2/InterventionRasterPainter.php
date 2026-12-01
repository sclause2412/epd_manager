<?php

declare(strict_types=1);

namespace App\Services\Epd2;

use App\Support\LogicalColors;
use Intervention\Image\Alignment;
use Intervention\Image\Format;
use Intervention\Image\Geometry\Factories\EllipseFactory;
use Intervention\Image\Geometry\Factories\PolygonFactory;
use Intervention\Image\Geometry\Factories\RectangleFactory;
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

    public function readPng(string $path): RasterImage
    {
        $image = $this->images->decodePath($path);
        throw_unless($image->origin()->format() === Format::PNG, RuntimeException::class, 'The raster image is not a PNG.');

        return new InterventionRasterImage($image);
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

    public function shape(RasterImage $image, string $shape, string $fill, string $stroke, int $strokeWidth, array $points): void
    {
        $canvas = $this->image($image);
        $fill = LogicalColors::toHex($fill);
        $stroke = LogicalColors::toHex($stroke);
        $width = $image->width();
        $height = $image->height();

        if ($shape === 'line') {
            $this->line($image, 0, 0, $width - 1, $height - 1, $stroke, $strokeWidth);

            return;
        }

        if ($shape === 'circle') {
            $canvas->drawEllipse(function (EllipseFactory $ellipse) use ($width, $height, $fill): void {
                $ellipse->at(intdiv($width, 2), intdiv($height, 2))->size($width, $height)->background($fill);
            });
            $this->ellipseOutline($canvas, $width, $height, $stroke);

            return;
        }

        if (in_array($shape, ['polygon', 'star'], true)) {
            $canvas->drawPolygon(function (PolygonFactory $polygon) use ($points, $fill, $stroke, $strokeWidth): void {
                foreach (array_chunk($points, 2) as $point) {
                    throw_if(count($point) !== 2, RuntimeException::class, 'Invalid raster polygon.');
                    $polygon->point($point[0], $point[1]);
                }
                $polygon->background($fill)->border($stroke, $strokeWidth);
            });

            return;
        }

        $canvas->drawRectangle(function (RectangleFactory $rectangle) use ($width, $height, $fill, $stroke, $strokeWidth): void {
            $rectangle->at(0, 0)->size($width - 1, $height - 1)->background($fill)->border($stroke, $strokeWidth);
        });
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

    public function bitmapText(string $text, string $color): RasterImage
    {
        throw_if($text === '', RuntimeException::class, 'Bitmap text must not be empty.');
        // Match the legacy GD 5 bitmap font dimensions for example displays.
        $image = $this->canvas(9 * strlen($text), 15, false);
        $font = new Font(size: 5, color: LogicalColors::toHex($color));
        $font->setAlignmentVertical(Alignment::TOP);
        $this->image($image)->text($text, 0, 0, $font);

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

    private function ellipseOutline(ImageInterface $canvas, int $width, int $height, string $color): void
    {
        $centerX = intdiv($width, 2);
        $centerY = intdiv($height, 2);
        $x = $centerX;
        $y = 0;
        $aSquared = $centerX * $centerX;
        $bSquared = $centerY * $centerY;
        $error = $centerX * $bSquared;

        do {
            foreach ([[$centerX + $x, $centerY + $y], [$centerX - $x, $centerY + $y], [$centerX + $x, $centerY - $y], [$centerX - $x, $centerY - $y]] as [$px, $py]) {
                if ($px >= 0 && $px < $width && $py >= 0 && $py < $height) {
                    $canvas->drawPixel($px, $py, $color);
                }
            }
            if ($x === 0) {
                break;
            }
            if ($error > 0) {
                $y++;
                $error -= 2 * $aSquared * $y;
            }
            if ($error <= 0) {
                $x--;
                $error += 2 * $bSquared * $x;
            }
        } while (true);
    }

    private function image(RasterImage $image): ImageInterface
    {
        throw_unless($image instanceof InterventionRasterImage, RuntimeException::class, 'The raster painter requires an Intervention image.');

        return $image->image();
    }
}
