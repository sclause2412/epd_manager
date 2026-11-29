<?php

declare(strict_types=1);

namespace App\Services\Epd2;

use GdImage;
use RuntimeException;

final class ExampleImageRenderer
{
    /**
     * @param  array<int, string>  $colors
     */
    public function render(string $pngPath, int $contentId, int $width, int $height, array $colors): void
    {
        throw_if($width < 1 || $height < 1, RuntimeException::class, 'Invalid example image dimensions.');

        $image = imagecreatetruecolor($width, $height);
        throw_unless($image instanceof GdImage, RuntimeException::class, 'Could not create example image.');

        $white = imagecolorallocate($image, 255, 255, 255);
        $red = imagecolorallocate($image, 255, 0, 0);
        $black = imagecolorallocate($image, 0, 0, 0);
        $yellow = imagecolorallocate($image, 255, 255, 0);
        if ($white === false || $red === false || $black === false || $yellow === false) {
            imagedestroy($image);
            throw new RuntimeException('Could not allocate example image colors.');
        }
        imagefill($image, 0, 0, $white);

        $weekday = $contentId === 1
            ? [
                1 => 'Montag',
                2 => 'Dienstag',
                3 => 'Mittwoch',
                4 => 'Donnerstag',
                5 => 'Freitag',
                6 => 'Samstag',
                7 => 'Sonntag',
            ][(int) date('N')]
            : date('l');
        $date = date('d.m.Y');

        $ratio = min($width / 800, $height / 480);
        $weekdayScale = max(1, (int) round(5 * $ratio));
        $dateScale = max(1, (int) round(4 * $ratio));
        $weekdayY = (int) round(($height * 190) / 480);
        $dateY = (int) round(($height * 300) / 480);

        if (count($colors) === 1) {
            $weekdayColor = match ($colors[0]) {
                'red' => $red,
                'yellow' => $yellow,
                default => $black,
            };
            $dateColor = $weekdayColor;
        } else {
            $weekdayColor = in_array('red', $colors, true) ? $red : $black;
            $dateColor = in_array('black', $colors, true) ? $black : $red;
        }

        $this->drawCenteredText($image, $weekday, $weekdayColor, $weekdayScale, $weekdayY);
        $this->drawCenteredText($image, $date, $dateColor, $dateScale, $dateY);

        if (! imagepng($image, $pngPath)) {
            imagedestroy($image);

            throw new RuntimeException('Could not write example PNG.');
        }

        imagedestroy($image);
    }

    private function drawCenteredText(
        GdImage $image,
        string $text,
        int $color,
        int $scale,
        int $centerY,
    ): void {
        $font = 5;
        $textWidth = imagefontwidth($font) * strlen($text);
        $textHeight = imagefontheight($font);
        throw_if($textWidth < 1 || $textHeight < 1, RuntimeException::class, 'Could not determine text image dimensions.');
        $textImage = imagecreatetruecolor($textWidth, $textHeight);
        throw_unless($textImage instanceof GdImage, RuntimeException::class, 'Could not create text image.');

        $white = imagecolorallocate($textImage, 255, 255, 255);
        if ($white === false) {
            imagedestroy($textImage);
            throw new RuntimeException('Could not allocate text image color.');
        }
        imagefill($textImage, 0, 0, $white);
        imagestring($textImage, $font, 0, 0, $text, $color);

        $targetWidth = min(imagesx($image), $textWidth * $scale);
        $targetHeight = min(imagesy($image), $textHeight * $scale);
        imagecopyresized(
            $image,
            $textImage,
            intdiv(imagesx($image) - $targetWidth, 2),
            $centerY - intdiv($targetHeight, 2),
            0,
            0,
            $targetWidth,
            $targetHeight,
            $textWidth,
            $textHeight,
        );
        imagedestroy($textImage);
    }
}
