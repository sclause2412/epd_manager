<?php

declare(strict_types=1);

namespace App\Services\Rendering\Raster;

use GdImage;
use Intervention\Image\Format;
use Intervention\Image\Geometry\Factories\RectangleFactory;
use Intervention\Image\Interfaces\ImageInterface;
use RuntimeException;

final class InterventionRasterImage implements RasterImage
{
    private ?string $bitmap = null;

    private int $bitmapOffset = 0;

    private int $bitmapStride = 0;

    private int $bitmapBytesPerPixel = 0;

    private bool $bitmapBottomUp = true;

    private int $width;

    private int $height;

    public function __construct(private ImageInterface $image)
    {
        $this->width = $image->width();
        $this->height = $image->height();
    }

    public function image(): ImageInterface
    {
        $this->bitmap = null;

        return $this->image;
    }

    public function width(): int
    {
        return $this->width;
    }

    public function height(): int
    {
        return $this->height;
    }

    public function rotate(float $angle, string $background): void
    {
        $this->bitmap = null;
        $this->image->rotate($angle, $background);
        $this->width = $this->image->width();
        $this->height = $this->image->height();
    }

    public function rotateNearest(float $angle, string $background): void
    {
        $source = clone $this->image;
        $this->rotate($angle, $background);
        $rotated = $source->driver()->createImage($this->width, $this->height)->fill($background);
        $sourceNative = $source->core()->native();
        $targetNative = $rotated->core()->native();
        $useNativePixels = $sourceNative instanceof GdImage && $targetNative instanceof GdImage && imageistruecolor($sourceNative);
        if ($useNativePixels) {
            throw_unless(imagealphablending($targetNative, false) && imagesavealpha($targetNative, true), RuntimeException::class, 'Could not preserve raster transparency.');
        }
        $radians = deg2rad($angle);
        $cosine = cos($radians);
        $sine = sin($radians);
        for ($y = 0; $y < $this->height; $y++) {
            for ($x = 0; $x < $this->width; $x++) {
                $relativeX = $x - (($this->width - 1) / 2);
                $relativeY = $y - (($this->height - 1) / 2);
                $sourceX = (int) round($cosine * $relativeX + $sine * $relativeY + (($source->width() - 1) / 2));
                $sourceY = (int) round(-$sine * $relativeX + $cosine * $relativeY + (($source->height() - 1) / 2));
                if ($sourceX < 0 || $sourceY < 0 || $sourceX >= $source->width() || $sourceY >= $source->height()) {
                    continue;
                }
                if ($useNativePixels) {
                    $pixel = imagecolorat($sourceNative, $sourceX, $sourceY);
                    throw_unless(is_int($pixel), RuntimeException::class, 'Could not read the source raster pixel.');
                    throw_unless(imagesetpixel($targetNative, $x, $y, $pixel), RuntimeException::class, 'Could not rotate the raster pixel.');

                    continue;
                }
                $color = $source->colorAt($sourceX, $sourceY);
                $rotated->drawRectangle(function (RectangleFactory $rectangle) use ($x, $y, $color): void {
                    $rectangle->at($x, $y)->size(0, 0)->background($color);
                });
            }
        }
        if ($useNativePixels) {
            throw_unless(imagealphablending($targetNative, true), RuntimeException::class, 'Could not restore raster alpha blending.');
        }
        $this->image = $rotated;
        $this->bitmap = null;
    }

    public function insert(RasterImage $image, int $x, int $y): void
    {
        throw_unless($image instanceof self, RuntimeException::class, 'Cannot composite incompatible raster images.');
        $this->bitmap = null;
        $this->image->insert($image->image, $x, $y);
    }

    public function rgb(int $x, int $y): int
    {
        throw_if($x < 0 || $y < 0 || $x >= $this->width() || $y >= $this->height(), RuntimeException::class, 'Raster pixel coordinates are out of bounds.');
        if ($this->bitmap === null) {
            $this->cacheBitmap();
        }

        $row = $this->bitmapBottomUp ? $this->height() - 1 - $y : $y;
        $offset = $this->bitmapOffset + ($row * $this->bitmapStride) + ($x * $this->bitmapBytesPerPixel);
        $bitmap = $this->bitmap;
        throw_unless(is_string($bitmap), RuntimeException::class, 'Could not read raster pixels.');

        return (ord($bitmap[$offset + 2]) << 16) | (ord($bitmap[$offset + 1]) << 8) | ord($bitmap[$offset]);
    }

    public function opacity(int $x, int $y): float
    {
        throw_if($x < 0 || $y < 0 || $x >= $this->width() || $y >= $this->height(), RuntimeException::class, 'Raster pixel coordinates are out of bounds.');
        $native = $this->image->core()->native();
        if ($native instanceof GdImage && imageistruecolor($native)) {
            $pixel = imagecolorat($native, $x, $y);
            throw_unless(is_int($pixel), RuntimeException::class, 'Could not read the raster alpha.');

            return 1.0 - (($pixel >> 24) & 127) / 127;
        }

        return $this->image->colorAt($x, $y)->alpha()->normalized();
    }

    public function resizeNearest(int $width, int $height): void
    {
        throw_if($width < 1 || $height < 1, RuntimeException::class, 'Invalid raster resize dimensions.');
        $sourceWidth = $this->width();
        $sourceHeight = $this->height();
        $resized = $this->image->driver()->createImage($width, $height);
        for ($sourceY = 0; $sourceY < $sourceHeight; $sourceY++) {
            $top = intdiv($sourceY * $height, $sourceHeight);
            $bottom = intdiv(($sourceY + 1) * $height, $sourceHeight);
            if ($top === $bottom) {
                continue;
            }

            for ($sourceX = 0; $sourceX < $sourceWidth; $sourceX++) {
                $left = intdiv($sourceX * $width, $sourceWidth);
                $right = intdiv(($sourceX + 1) * $width, $sourceWidth);
                if ($left === $right) {
                    continue;
                }

                $color = $this->image->colorAt($sourceX, $sourceY);
                $resized->drawRectangle(function (RectangleFactory $rectangle) use ($left, $top, $right, $bottom, $color): void {
                    $rectangle->at($left, $top)->size($right - $left - 1, $bottom - $top - 1)->background($color);
                });
            }
        }
        $this->image = $resized;
        $this->width = $width;
        $this->height = $height;
        $this->bitmap = null;
    }

    public function resize(int $width, int $height): void
    {
        $this->image->resize($width, $height);
        $this->width = $this->image->width();
        $this->height = $this->image->height();
        $this->bitmap = null;
    }

    public function crop(int $width, int $height, int $x, int $y): void
    {
        $this->image->crop($width, $height, $x, $y);
        $this->width = $this->image->width();
        $this->height = $this->image->height();
        $this->bitmap = null;
    }

    public function png(): string
    {
        return (string) $this->image->encodeUsingFormat(Format::PNG);
    }

    private function cacheBitmap(): void
    {
        // Bulk export avoids constructing an Intervention color object for every display pixel.
        $bitmap = (string) $this->image->encodeUsingFormat(Format::BMP);
        throw_if(strlen($bitmap) < 54, RuntimeException::class, 'Invalid raster bitmap header.');
        $header = unpack('a2signature/Vsize/Vreserved/Voffset/Vdib/Vwidth/Vheight/vplanes/vbits/Vcompression', substr($bitmap, 0, 34));
        throw_unless(is_array($header)
            && is_int($header['height'])
            && is_int($header['offset'])
            && is_int($header['dib'])
            && is_int($header['bits'])
            && $header['signature'] === 'BM'
            && $header['dib'] >= 40
            && $header['width'] === $this->width()
            && $header['planes'] === 1
            && in_array($header['bits'], [24, 32], true)
            && $header['compression'] === 0, RuntimeException::class, 'Unsupported raster bitmap format.');
        $height = $header['height'] > 0x7FFFFFFF ? $header['height'] - 0x100000000 : $header['height'];
        throw_unless(abs($height) === $this->height(), RuntimeException::class, 'Invalid raster bitmap dimensions.');
        $stride = intdiv(($this->width() * $header['bits']) + 31, 32) * 4;
        throw_if($header['offset'] < 14 + $header['dib'] || strlen($bitmap) < $header['offset'] + $stride * $this->height(), RuntimeException::class, 'Incomplete raster bitmap.');

        $this->bitmapOffset = $header['offset'];
        $this->bitmapStride = $stride;
        $this->bitmapBytesPerPixel = intdiv($header['bits'], 8);
        $this->bitmapBottomUp = $height > 0;
        $this->bitmap = $bitmap;
    }
}
