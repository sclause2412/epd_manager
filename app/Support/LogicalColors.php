<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

final class LogicalColors
{
    public const REFERENCE_HEX = [
        'black' => '#000000',
        'white' => '#FFFFFF',
        'red' => '#FF0000',
        'yellow' => '#FFFF00',
    ];

    public static function toHex(string $color): string
    {
        if (isset(self::REFERENCE_HEX[$color])) {
            return self::REFERENCE_HEX[$color];
        }

        if (preg_match('/^#[0-9A-Fa-f]{6}$/', $color) === 1) {
            return strtoupper($color);
        }

        throw new InvalidArgumentException('Color must be a supported logical color or a six-digit HEX value.');
    }

    /**
     * @return array{int, int, int}
     */
    public static function toRgb(string $color): array
    {
        $hex = self::toHex($color);

        return [
            (int) hexdec(substr($hex, 1, 2)),
            (int) hexdec(substr($hex, 3, 2)),
            (int) hexdec(substr($hex, 5, 2)),
        ];
    }
}
