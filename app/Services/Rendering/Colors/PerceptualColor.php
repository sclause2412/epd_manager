<?php

declare(strict_types=1);

namespace App\Services\Rendering\Colors;

final class PerceptualColor
{
    /** @return array{float, float, float} */
    public static function lab(int $rgb): array
    {
        $red = self::linear(($rgb >> 16) & 255);
        $green = self::linear(($rgb >> 8) & 255);
        $blue = self::linear($rgb & 255);
        $x = self::labCurve(($red * 0.4124564 + $green * 0.3575761 + $blue * 0.1804375) / 0.95047);
        $y = self::labCurve($red * 0.2126729 + $green * 0.7151522 + $blue * 0.0721750);
        $z = self::labCurve(($red * 0.0193339 + $green * 0.1191920 + $blue * 0.9503041) / 1.08883);

        return [116 * $y - 16, 500 * ($x - $y), 200 * ($y - $z)];
    }

    /**
     * @param  array{float, float, float}  $first
     * @param  array{float, float, float}  $second
     */
    public static function deltaE2000(array $first, array $second): float
    {
        [$l1, $a1, $b1] = $first;
        [$l2, $a2, $b2] = $second;
        $c1 = hypot($a1, $b1);
        $c2 = hypot($a2, $b2);
        $meanC = ($c1 + $c2) / 2;
        $g = (1 - sqrt($meanC ** 7 / ($meanC ** 7 + 6103515625))) / 2;
        $a1 *= 1 + $g;
        $a2 *= 1 + $g;
        $c1 = hypot($a1, $b1);
        $c2 = hypot($a2, $b2);
        $h1 = self::hue($a1, $b1);
        $h2 = self::hue($a2, $b2);

        $deltaL = $l2 - $l1;
        $deltaC = $c2 - $c1;
        $deltaHue = $h2 - $h1;
        if ($c1 * $c2 === 0.0) {
            $deltaHue = 0.0;
        } elseif ($deltaHue > 180) {
            $deltaHue -= 360;
        } elseif ($deltaHue < -180) {
            $deltaHue += 360;
        }
        $deltaH = 2 * sqrt($c1 * $c2) * sin(deg2rad($deltaHue / 2));
        $meanL = ($l1 + $l2) / 2;
        $meanC = ($c1 + $c2) / 2;
        if ($c1 * $c2 === 0.0) {
            $meanH = $h1 + $h2;
        } elseif (abs($h1 - $h2) <= 180) {
            $meanH = ($h1 + $h2) / 2;
        } else {
            $meanH = ($h1 + $h2 + ($h1 + $h2 < 360 ? 360 : -360)) / 2;
        }
        $t = 1 - 0.17 * cos(deg2rad($meanH - 30))
            + 0.24 * cos(deg2rad(2 * $meanH))
            + 0.32 * cos(deg2rad(3 * $meanH + 6))
            - 0.20 * cos(deg2rad(4 * $meanH - 63));
        $sl = 1 + 0.015 * ($meanL - 50) ** 2 / sqrt(20 + ($meanL - 50) ** 2);
        $sc = 1 + 0.045 * $meanC;
        $sh = 1 + 0.015 * $meanC * $t;
        $rt = -2 * sqrt($meanC ** 7 / ($meanC ** 7 + 6103515625))
            * sin(deg2rad(60 * exp(-(($meanH - 275) / 25) ** 2)));
        $lightness = $deltaL / $sl;
        $chroma = $deltaC / $sc;
        $hue = $deltaH / $sh;

        return sqrt($lightness ** 2 + $chroma ** 2 + $hue ** 2 + $rt * $chroma * $hue);
    }

    private static function linear(int $channel): float
    {
        $value = $channel / 255;

        return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
    }

    private static function labCurve(float $value): float
    {
        return $value > 216 / 24389 ? $value ** (1 / 3) : (24389 / 27 * $value + 16) / 116;
    }

    private static function hue(float $a, float $b): float
    {
        if ($a === 0.0 && $b === 0.0) {
            return 0.0;
        }
        $degrees = rad2deg(atan2($b, $a));

        return $degrees < 0 ? $degrees + 360 : $degrees;
    }
}
