<?php

declare(strict_types=1);

namespace App\Services\Epd2;

use RuntimeException;

final class ExampleImageRenderer
{
    public function __construct(private readonly RasterPainter $painter) {}

    /**
     * @param  array<int, string>  $colors
     */
    public function render(string $pngPath, int $contentId, int $width, int $height, array $colors): void
    {
        throw_if($width < 1 || $height < 1, RuntimeException::class, 'Invalid example image dimensions.');

        $image = $this->painter->canvas($width, $height, false);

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
                'red' => 'red',
                'yellow' => 'yellow',
                default => 'black',
            };
            $dateColor = $weekdayColor;
        } else {
            $weekdayColor = in_array('red', $colors, true) ? 'red' : 'black';
            $dateColor = in_array('black', $colors, true) ? 'black' : 'red';
        }

        $this->drawCenteredText($image, $weekday, $weekdayColor, $weekdayScale, $weekdayY);
        $this->drawCenteredText($image, $date, $dateColor, $dateScale, $dateY);

        $png = $image->png();
        throw_if(file_put_contents($pngPath, $png) !== strlen($png), RuntimeException::class, 'Could not write example PNG.');
    }

    private function drawCenteredText(
        RasterImage $image,
        string $text,
        string $color,
        int $scale,
        int $centerY,
    ): void {
        $textImage = $this->painter->bitmapText($text, $color);
        $textWidth = $textImage->width();
        $textHeight = $textImage->height();

        $targetWidth = min($image->width(), $textWidth * $scale);
        $targetHeight = min($image->height(), $textHeight * $scale);
        $textImage->resizeNearest($targetWidth, $targetHeight);
        $image->insert($textImage, intdiv($image->width() - $targetWidth, 2), $centerY - intdiv($targetHeight, 2));
    }
}
