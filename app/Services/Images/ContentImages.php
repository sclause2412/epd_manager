<?php

declare(strict_types=1);

namespace App\Services\Images;

use App\Services\Rendering\Raster\RasterPainter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class ContentImages
{
    public function __construct(private readonly RasterPainter $painter) {}

    public function normalize(string $bytes, int $width, int $height): string
    {
        throw_if(strlen($bytes) > config()->integer('images.max_bytes'), RuntimeException::class, 'The image exceeds the maximum size.');
        $info = $this->painter->inspectImage($bytes);
        throw_if($info['width'] < 1 || $info['height'] < 1 || $info['width'] > 20000 || $info['height'] > 20000 || config()->integer('images.max_pixels') < $info['width'] * $info['height'], RuntimeException::class, 'The image dimensions exceed the permitted limit.');
        throw_if($this->isAnimatedPngOrWebp($bytes, $info['type']), RuntimeException::class, 'Animated images are not supported.');
        if ($info['type'] === 'gif') {
            $this->validateGif($bytes);
        }
        if ($info['type'] === 'avif') {
            $this->validateAvif($bytes);
        }

        return $this->painter->normalizeImage($bytes, $width, $height);
    }

    public function store(string $contentId, string $png): string
    {
        $path = "content-images/$contentId/".Str::uuid().'.png';
        throw_unless(Storage::disk('local')->put($path, $png), RuntimeException::class, 'The image could not be stored.');

        return $path;
    }

    public function read(string $contentId, string $path): string
    {
        $prefix = preg_quote("content-images/$contentId/", '/');
        throw_unless(preg_match('/^'.$prefix.'[0-9a-f-]{36}\.png$/D', $path) === 1, RuntimeException::class, 'Invalid content image path.');
        $bytes = Storage::disk('local')->get($path);
        throw_unless(is_string($bytes), RuntimeException::class, 'The content image is missing.');

        return $bytes;
    }

    /** @param array<string, mixed> $layout
     * @return array<string, mixed>
     */
    public function copyLayout(array $layout, string $sourceId, string $targetId): array
    {
        $elements = $layout['elements'] ?? [];
        throw_unless(is_array($elements), RuntimeException::class, 'Content layout elements must be an array.');
        foreach ($elements as $index => $element) {
            if (is_array($element) && ($element['type'] ?? null) === 'image' && is_array($element['settings'] ?? null)) {
                $asset = $element['settings']['asset'] ?? null;
                if (is_string($asset) && $asset !== '') {
                    $element['settings']['asset'] = $this->store($targetId, $this->read($sourceId, $asset));
                    $elements[$index] = $element;
                }
            }
        }
        if (array_key_exists('elements', $layout)) {
            $layout['elements'] = $elements;
        }

        return $layout;
    }

    private function isAnimatedPngOrWebp(string $bytes, string $type): bool
    {
        if ($type === 'png') {
            $offset = 8;
            while ($offset + 12 <= strlen($bytes)) {
                $length = (ord($bytes[$offset]) << 24) | (ord($bytes[$offset + 1]) << 16) | (ord($bytes[$offset + 2]) << 8) | ord($bytes[$offset + 3]);
                $chunk = substr($bytes, $offset + 4, 4);
                if ($chunk === 'acTL') {
                    return true;
                }
                if ($chunk === 'IDAT' || $length > strlen($bytes) - $offset - 12) {
                    break;
                }
                $offset += $length + 12;
            }
        }

        return $type === 'webp' && substr($bytes, 12, 4) === 'VP8X' && (ord($bytes[20] ?? "\0") & 2) !== 0;
    }

    private function validateAvif(string $bytes): void
    {
        $length = strlen($bytes);
        $offset = 0;
        while ($offset < $length) {
            throw_if($length - $offset < 8, RuntimeException::class, 'The image could not be decoded.');
            $size = $this->uint32($bytes, $offset);
            $type = substr($bytes, $offset + 4, 4);
            $header = 8;
            if ($size === 1) {
                throw_if($length - $offset < 16 || substr($bytes, $offset + 8, 4) !== "\0\0\0\0", RuntimeException::class, 'The image could not be decoded.');
                $size = $this->uint32($bytes, $offset + 12);
                $header = 16;
            } elseif ($size === 0) {
                $size = $length - $offset;
            }
            throw_if($size < $header || $size > $length - $offset, RuntimeException::class, 'The image could not be decoded.');
            throw_if($type === 'moov', RuntimeException::class, 'Animated images are not supported.');
            if ($type === 'ftyp') {
                throw_if($size < $header + 8 || ($size - $header - 8) % 4 !== 0, RuntimeException::class, 'The image could not be decoded.');
                $brands = substr($bytes, $offset + $header, 4).substr($bytes, $offset + $header + 8, $size - $header - 8);
                throw_if(in_array('avis', str_split($brands, 4), true), RuntimeException::class, 'Animated images are not supported.');
            }
            $offset += $size;
        }
    }

    private function uint32(string $bytes, int $offset): int
    {
        return (ord($bytes[$offset]) << 24) | (ord($bytes[$offset + 1]) << 16) | (ord($bytes[$offset + 2]) << 8) | ord($bytes[$offset + 3]);
    }

    private function validateGif(string $bytes): void
    {
        $length = strlen($bytes);
        throw_if($length < 13, RuntimeException::class, 'The image could not be decoded.');
        $packed = ord($bytes[10]);
        $offset = 13 + (($packed & 0x80) !== 0 ? 3 * (1 << (($packed & 7) + 1)) : 0);
        $frames = 0;
        while ($offset < $length) {
            $block = ord($bytes[$offset++]);
            if ($block === 0x3B) {
                return;
            }
            if ($block === 0x2C) {
                throw_if(++$frames > 1, RuntimeException::class, 'Animated images are not supported.');
                throw_if($offset + 9 > $length, RuntimeException::class, 'The image could not be decoded.');
                $width = ord($bytes[$offset + 4]) | (ord($bytes[$offset + 5]) << 8);
                $height = ord($bytes[$offset + 6]) | (ord($bytes[$offset + 7]) << 8);
                throw_unless($width > 0 && $height > 0 && $width <= 20000 && $height <= 20000 && $width * $height <= config()->integer('images.max_pixels'), RuntimeException::class, 'The image dimensions exceed the permitted limit.');
                $descriptor = ord($bytes[$offset + 8]);
                $offset += 9 + (($descriptor & 0x80) !== 0 ? 3 * (1 << (($descriptor & 7) + 1)) : 0) + 1;
            } elseif ($block === 0x21) {
                $offset++;
            } else {
                throw new RuntimeException('The image could not be decoded.');
            }
            do {
                throw_if($offset >= $length, RuntimeException::class, 'The image could not be decoded.');
                $size = ord($bytes[$offset++]);
                $offset += $size;
            } while ($size !== 0);
        }
        throw new RuntimeException('The image could not be decoded.');
    }
}
