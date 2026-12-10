<?php

declare(strict_types=1);

namespace App\Services\Epd2;

use RuntimeException;

final class DisplayRasterEncoder
{
    public function __construct(private readonly Epd2Encoder $encoder) {}

    /**
     * @param  array<string, array{name: string, hex: string}>  $palette
     * @param  list<string>  $names
     */
    public function encodeIndexed(string $png, array $palette, array $names, int $rotation, int $version): string
    {
        $image = imagecreatefromstring($png);
        throw_unless($image !== false && ! imageistruecolor($image), RuntimeException::class, 'The finished rendering does not have an indexed palette.');
        $dimensions = getimagesizefromstring($png);
        throw_unless(is_array($dimensions), RuntimeException::class, 'The finished rendering dimensions could not be read.');
        $planes = [null];
        foreach (array_slice(array_values($palette), 1) as $color) {
            $index = array_search(strtolower(trim($color['name'])), $names, true);
            throw_unless(is_int($index), RuntimeException::class, 'The display is missing a required content color.');
            $planes[] = $index;
        }

        return $this->encoder->encodeCoordinates(
            $dimensions[0],
            $dimensions[1],
            count($names),
            static function (int $x, int $y) use ($image, $planes): ?int {
                $index = imagecolorat($image, $x, $y);
                throw_unless(is_int($index) && array_key_exists($index, $planes), RuntimeException::class, 'The finished rendering has an invalid palette index.');

                return $planes[$index];
            },
            $rotation,
            $version,
        );
    }
}
