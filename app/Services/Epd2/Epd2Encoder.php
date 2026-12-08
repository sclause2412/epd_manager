<?php

declare(strict_types=1);

namespace App\Services\Epd2;

use App\Services\Rendering\Raster\RasterImage;
use RuntimeException;

final class Epd2Encoder
{
    public const MAX_BYTES = 50 * 1024 * 1024;

    /**
     * @param  callable(int, int, int): ?int  $planeForColor
     */
    public function encode(RasterImage $image, int $planeCount, callable $planeForColor, int $rotation = 0, int $version = 1): string
    {
        return match ($version) {
            1 => $this->encodeV1($image, $planeCount, $planeForColor, $rotation),
            2 => $this->encodeV2($image, $planeCount, $planeForColor, $rotation),
            default => throw new RuntimeException('Invalid EPD2 format version.'),
        };
    }

    /**
     * @param  callable(int, int, int): ?int  $planeForColor
     */
    public function encodeV1(RasterImage $image, int $planeCount, callable $planeForColor, int $rotation = 0): string
    {
        $width = $image->width();
        $height = $image->height();
        throw_if($width < 1 || $height < 1 || $width > 65535 || $height > 65535, RuntimeException::class, 'Invalid EPD2 dimensions.');
        throw_if($planeCount < 1 || $planeCount > 255, RuntimeException::class, 'Invalid EPD2 color count.');
        throw_unless(in_array($rotation, [0, 90, 180, 270], true), RuntimeException::class, 'Invalid EPD2 rotation.');

        $outputWidth = in_array($rotation, [90, 270], true) ? $height : $width;
        $outputHeight = in_array($rotation, [90, 270], true) ? $width : $height;
        $planeSize = ImageProcessor::planeSize($width, $height);
        $size = ImageProcessor::totalSize($width, $height, $planeCount);
        throw_if($size > self::MAX_BYTES, RuntimeException::class, 'The EPD2 output exceeds the 50 MB limit.');
        $planes = array_fill(0, $planeCount, str_repeat("\0", $planeSize));

        for ($index = 0; $index < $width * $height; $index++) {
            $outputX = $index % $outputWidth;
            $outputY = intdiv($index, $outputWidth);
            [$x, $y] = match ($rotation) {
                0 => [$outputX, $outputY],
                90 => [$width - 1 - $outputY, $outputX],
                180 => [$width - 1 - $outputX, $height - 1 - $outputY],
                270 => [$outputY, $height - 1 - $outputX],
            };
            $plane = $planeForColor($image->rgb($x, $y), $x, $y);
            if ($plane === null) {
                continue;
            }
            throw_if($plane < 0 || $plane >= $planeCount, RuntimeException::class, 'Invalid EPD2 color plane.');
            $this->setPixel($planes[$plane], $index);
        }

        return pack('nnC', $outputWidth, $outputHeight, $planeCount).implode('', $planes);
    }

    /**
     * @param  callable(int, int, int): ?int  $planeForColor
     */
    public function encodeV2(RasterImage $image, int $planeCount, callable $planeForColor, int $rotation = 0): string
    {
        $width = $image->width();
        $height = $image->height();
        throw_if($width < 1 || $height < 1 || $width > 65535 || $height > 65535, RuntimeException::class, 'Invalid EPD2 dimensions.');
        throw_if($planeCount < 1 || $planeCount > 255, RuntimeException::class, 'Invalid EPD2 color count.');
        throw_unless(in_array($rotation, [0, 90, 180, 270], true), RuntimeException::class, 'Invalid EPD2 rotation.');

        $outputWidth = in_array($rotation, [90, 270], true) ? $height : $width;
        $outputHeight = in_array($rotation, [90, 270], true) ? $width : $height;
        $planeSize = ImageProcessor::planeSize($outputWidth, $outputHeight);
        $planes = array_fill(0, $planeCount, str_repeat("\0", $planeSize));

        for ($index = 0; $index < $outputWidth * $outputHeight; $index++) {
            $outputX = $index % $outputWidth;
            $outputY = intdiv($index, $outputWidth);
            [$x, $y] = match ($rotation) {
                0 => [$outputX, $outputY],
                90 => [$width - 1 - $outputY, $outputX],
                180 => [$width - 1 - $outputX, $height - 1 - $outputY],
                270 => [$outputY, $height - 1 - $outputX],
            };
            $plane = $planeForColor($image->rgb($x, $y), $x, $y);
            if ($plane === null) {
                continue;
            }
            throw_if($plane < 0 || $plane >= $planeCount, RuntimeException::class, 'Invalid EPD2 color plane.');
            $this->setPixel($planes[$plane], $index);
        }

        $header = 'EPD2'.chr(2).pack('nn', $outputWidth, $outputHeight).chr($planeCount);
        $records = '';
        foreach ($planes as $plane) {
            $payload = $this->encodePlane($plane);
            throw_if(strlen($payload) > 0xFFFFFFFF, RuntimeException::class, 'The EPD2 V2 payload is too large.');
            $records .= pack('N', strlen($payload)).$payload;
        }
        $binary = $header.$records;
        throw_if(strlen($binary) > self::MAX_BYTES, RuntimeException::class, 'The EPD2 output exceeds the 50 MB limit.');

        return $binary;
    }

    private function encodePlane(string $plane): string
    {
        $size = strlen($plane);
        $output = '';
        $offset = 0;

        while ($offset < $size) {
            $remaining = $size - $offset;

            $zeroLength = 0;
            while ($zeroLength < $remaining && $plane[$offset + $zeroLength] === "\0") {
                $zeroLength++;
            }
            if ($zeroLength > 0) {
                $lengthSize = $this->encodedLengthSize($zeroLength);
                $zeroCost = 1 + $lengthSize;
                $literalCost = 1 + $lengthSize + $zeroLength;
                if ($zeroCost < $literalCost) {
                    $output .= $this->encodeLengthBlock(3, $zeroLength);
                    $offset += $zeroLength;

                    continue;
                }
            }

            $repeatLength = 1;
            $value = $plane[$offset];
            while ($repeatLength < $remaining && $plane[$offset + $repeatLength] === $value) {
                $repeatLength++;
            }
            if ($repeatLength >= 2) {
                $lengthSize = $this->encodedLengthSize($repeatLength);
                $repeatCost = 2 + $lengthSize;
                $literalCost = 1 + $lengthSize + $repeatLength;
                if ($repeatCost < $literalCost) {
                    $output .= $this->encodeLengthBlock(1, $repeatLength).$value;
                    $offset += $repeatLength;

                    continue;
                }
            }

            $copy = $this->findCopyBlock($plane, $offset);
            if ($copy !== null) {
                [$templateLength, $repetitionCount, $emitted] = $copy;
                $lengthSize = $this->encodedLengthSize($emitted);
                $literalCost = 1 + $lengthSize + $emitted;
                $copyCost = 2 + $templateLength;
                if ($copyCost < $literalCost) {
                    $output .= chr(0x80 | $templateLength).chr($repetitionCount)
                        .substr($plane, $offset, $templateLength);
                    $offset += $emitted;

                    continue;
                }
            }

            $literalLength = 1;
            while ($offset + $literalLength < $size && $literalLength < 31) {
                $next = $offset + $literalLength;
                $zeroLength = 0;
                while ($next + $zeroLength < $size && $plane[$next + $zeroLength] === "\0") {
                    $zeroLength++;
                }
                if ($zeroLength >= 2) {
                    break;
                }
                $nextRepeat = 1;
                while ($next + $nextRepeat < $size && $plane[$next + $nextRepeat] === $plane[$next]) {
                    $nextRepeat++;
                }
                if ($nextRepeat >= 2) {
                    break;
                }
                $literalLength++;
            }
            $output .= $this->encodeLiteral(substr($plane, $offset, $literalLength));
            $offset += $literalLength;
        }

        return $output;
    }

    /**
     * @return array{int, int, int}|null
     */
    private function findCopyBlock(string $plane, int $offset): ?array
    {
        $remaining = strlen($plane) - $offset;
        $best = null;

        for ($templateLength = 2; $templateLength <= min(63, $remaining); $templateLength++) {
            $template = substr($plane, $offset, $templateLength);
            $repetitions = 1;
            while ($repetitions < 255
                && ($repetitions + 1) * $templateLength <= $remaining
                && substr($plane, $offset + ($repetitions * $templateLength), $templateLength) === $template) {
                $repetitions++;
            }
            if ($repetitions >= 2) {
                $emitted = $repetitions * $templateLength;
                $copyCost = 2 + $templateLength;
                $lengthSize = $this->encodedLengthSize($emitted);
                $literalCost = 1 + $lengthSize + $emitted;
                if ($copyCost < $literalCost
                    && ($best === null || $emitted > $best[2] || ($emitted === $best[2] && $templateLength < $best[0]))) {
                    $best = [$templateLength, $repetitions, $emitted];
                }
            }
        }

        return $best;
    }

    private function encodeLiteral(string $literal): string
    {
        $length = strlen($literal);

        return $this->encodeLengthBlock(0, $length).$literal;
    }

    private function encodeLengthBlock(int $type, int $length): string
    {
        if ($length <= 31) {
            return chr(($type << 6) | $length);
        }

        [$initial, $digits] = $this->encodeLengthBytes($length);

        $control = chr(($type << 6) | 0x20 | $initial);
        $lengthBytes = '';
        $lastIndex = count($digits) - 1;
        foreach ($digits as $index => $digit) {
            $lengthBytes .= chr(($index === $lastIndex ? 0 : 0x80) | $digit);
        }

        return $control.$lengthBytes;
    }

    /**
     * @return array{int, list<int>}
     */
    private function encodeLengthBytes(int $length): array
    {
        for ($continuations = 1; $continuations <= 4; $continuations++) {
            $power = 128 ** $continuations;
            $initial = intdiv($length, $power);
            if ($initial <= 31) {
                $remainder = $length % $power;
                $digits = array_fill(0, $continuations, 0);
                for ($index = $continuations - 1; $index >= 0; $index--) {
                    $digits[$index] = $remainder % 128;
                    $remainder = intdiv($remainder, 128);
                }

                return [$initial, array_values($digits)];
            }
        }

        throw new RuntimeException('EPD2 length exceeds the supported encoding range.');
    }

    private function encodedLengthSize(int $length): int
    {
        if ($length <= 31) {
            return 0;
        }

        [$initial, $digits] = $this->encodeLengthBytes($length);

        return count($digits);
    }

    private function setPixel(string &$plane, int $index): void
    {
        $byte = intdiv($index, 8);
        $plane[$byte] = chr(ord($plane[$byte]) | (1 << ($index % 8)));
    }
}
