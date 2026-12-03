<?php

declare(strict_types=1);

namespace App\Support;

use DomainException;
use InvalidArgumentException;

final class ContentDimensionValidator
{
    public static function validateBaseDimensions(int $width, int $height): void
    {
        throw_if($width < 1 || $height < 1 || $width > 4000 || $height > 4000, InvalidArgumentException::class, 'Logical content dimensions must be between 1 and 4000 pixels.');
    }

    public static function normalizeAspectRatio(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $value = strtolower(trim($value));
        if (preg_match('/^([1-9][0-9]*)\s*:\s*([1-9][0-9]*)$/', $value, $matches) === 1) {
            $width = (int) $matches[1];
            $height = (int) $matches[2];
            $divisor = self::greatestCommonDivisor($width, $height);

            return ($width / $divisor).':'.($height / $divisor);
        }

        throw_if(! is_numeric($value) || (float) $value <= 0, InvalidArgumentException::class, 'Aspect ratio must be a fraction or positive decimal.');

        $ratio = (float) $value;
        foreach (['1:1' => 1.0, '4:3' => 4 / 3, '3:2' => 1.5, '16:9' => 16 / 9, '16:10' => 1.6, '21:9' => 21 / 9] as $fraction => $knownRatio) {
            if (abs($ratio - $knownRatio) < 0.00005) {
                return $fraction;
            }
        }

        return rtrim(rtrim(number_format($ratio, 4, '.', ''), '0'), '.');
    }

    public static function validateRange(
        int $minimum,
        int $maximum,
        int $minimumAllowed,
        int $maximumAllowed,
    ): void {
        throw_if($minimum < 1 || $maximum > 4000 || $minimum > $maximum
            || $minimumAllowed < 1 || $maximumAllowed > 4000
            || $minimumAllowed > $maximumAllowed, InvalidArgumentException::class, 'Invalid display dimension range.');
    }

    public static function isCompatible(
        int $baseWidth,
        int $baseHeight,
        int $allowedWidthMinimum,
        int $allowedWidthMaximum,
        int $allowedHeightMinimum,
        int $allowedHeightMaximum,
        ?string $aspectRatio,
        float $aspectTolerance,
        int $displayWidth,
        int $displayHeight,
        int $rotation = 0,
    ): bool {
        self::validateBaseDimensions($baseWidth, $baseHeight);
        [$displayWidth, $displayHeight] = self::contentOrientedDisplayDimensions($displayWidth, $displayHeight, $rotation);

        if ($displayWidth < $allowedWidthMinimum || $displayWidth > $allowedWidthMaximum
            || $displayHeight < $allowedHeightMinimum || $displayHeight > $allowedHeightMaximum
        ) {
            return false;
        }

        $normalizedAspect = self::normalizeAspectRatio($aspectRatio);
        $targetRatio = $normalizedAspect === null
            ? $baseWidth / $baseHeight
            : self::ratioValue($normalizedAspect);
        $displayRatio = $displayWidth / $displayHeight;

        return abs($targetRatio - $displayRatio) / $targetRatio * 100 <= $aspectTolerance;
    }

    /**
     * @return array{compatible: bool, aspectRatio: string, deviation: float, reference: 'configured'|'base'}
     */
    public static function evaluateDisplayCompatibility(
        int $baseWidth,
        int $baseHeight,
        int $allowedWidthMinimum,
        int $allowedWidthMaximum,
        int $allowedHeightMinimum,
        int $allowedHeightMaximum,
        ?string $aspectRatio,
        float $aspectTolerance,
        int $displayWidth,
        int $displayHeight,
        int $rotation = 0,
    ): array {
        self::validateBaseDimensions($baseWidth, $baseHeight);
        self::validateBaseDimensions($displayWidth, $displayHeight);
        self::validateRange(
            $allowedWidthMinimum,
            $allowedWidthMaximum,
            $allowedHeightMinimum,
            $allowedHeightMaximum,
        );
        throw_if(! is_finite($aspectTolerance) || $aspectTolerance < 0 || $aspectTolerance > 100, InvalidArgumentException::class, 'Aspect ratio tolerance must be between 0 and 100 percent.');

        $normalizedAspect = self::normalizeAspectRatio($aspectRatio);
        $referenceRatio = $normalizedAspect === null
            ? $baseWidth / $baseHeight
            : self::ratioValue($normalizedAspect);
        throw_if(! is_finite($referenceRatio) || $referenceRatio <= 0, InvalidArgumentException::class, 'Aspect ratio must be a positive number.');

        [$orientedWidth, $orientedHeight] = self::contentOrientedDisplayDimensions($displayWidth, $displayHeight, $rotation);
        $displayAspectRatio = self::normalizeAspectRatio($orientedWidth.':'.$orientedHeight);

        throw_if($displayAspectRatio === null, InvalidArgumentException::class, 'Display dimensions must be positive.');

        return [
            'compatible' => self::isCompatible(
                $baseWidth,
                $baseHeight,
                $allowedWidthMinimum,
                $allowedWidthMaximum,
                $allowedHeightMinimum,
                $allowedHeightMaximum,
                $normalizedAspect,
                $aspectTolerance,
                $displayWidth,
                $displayHeight,
                $rotation,
            ),
            'aspectRatio' => $displayAspectRatio,
            'deviation' => abs($referenceRatio - $orientedWidth / $orientedHeight) / $referenceRatio * 100,
            'reference' => $normalizedAspect === null ? 'base' : 'configured',
        ];
    }

    /** @return array{int, int} */
    public static function contentOrientedDisplayDimensions(int $width, int $height, int $rotation): array
    {
        self::validateBaseDimensions($width, $height);
        throw_unless(in_array($rotation, [0, 90, 180, 270], true), InvalidArgumentException::class, 'Invalid content rotation.');

        return in_array($rotation, [90, 270], true) ? [$height, $width] : [$width, $height];
    }

    /**
     * @return array{minimum: int, maximum: int}
     */
    public static function calculateCompatibleHeightRange(
        int $width,
        ?string $aspectRatio,
        float $aspectTolerance,
    ): array {
        throw_if($width < 1 || $width > 4000, InvalidArgumentException::class, 'Display width must be between 1 and 4000 pixels.');
        throw_if($aspectTolerance < 0 || $aspectTolerance > 100, InvalidArgumentException::class, 'Aspect ratio tolerance must be between 0 and 100 percent.');

        $normalizedAspect = self::normalizeAspectRatio($aspectRatio);
        throw_if($normalizedAspect === null, InvalidArgumentException::class, 'An aspect ratio is required to calculate display sizes.');

        $targetRatio = self::ratioValue($normalizedAspect);
        throw_if(! is_finite($targetRatio) || $targetRatio <= 0, InvalidArgumentException::class, 'Aspect ratio must be a positive number.');

        $maximumCompatibleRatio = $targetRatio * (1 + $aspectTolerance / 100);
        $minimumHeight = max(1, (int) ceil($width / $maximumCompatibleRatio));

        $minimumCompatibleRatio = $targetRatio * (1 - $aspectTolerance / 100);
        $maximumHeight = $minimumCompatibleRatio <= 0
            ? 4000
            : min(4000, (int) floor($width / $minimumCompatibleRatio));

        throw_if($minimumHeight > $maximumHeight, DomainException::class, 'No integer display height between 1 and 4000 pixels matches this width, ratio, and tolerance.');

        return [
            'minimum' => $minimumHeight,
            'maximum' => $maximumHeight,
        ];
    }

    private static function ratioValue(string $aspectRatio): float
    {
        if (str_contains($aspectRatio, ':')) {
            [$width, $height] = array_map('intval', explode(':', $aspectRatio, 2));

            return $width / $height;
        }

        return (float) $aspectRatio;
    }

    private static function greatestCommonDivisor(int $width, int $height): int
    {
        while ($height !== 0) {
            [$width, $height] = [$height, $width % $height];
        }

        return $width;
    }
}
