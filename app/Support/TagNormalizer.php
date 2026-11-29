<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;

final class TagNormalizer
{
    public static function normalize(string $value): string
    {
        $value = trim(strtr($value, [
            'ä' => 'ae',
            'ö' => 'oe',
            'ü' => 'ue',
            'ß' => 'ss',
            'Ä' => 'ae',
            'Ö' => 'oe',
            'Ü' => 'ue',
        ]));
        $value = Str::ascii($value);
        $value = Str::lower($value);
        $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
        $value = trim(preg_replace('/-+/', '-', $value) ?? '', '-');

        throw_if($value === '', InvalidArgumentException::class, 'Tag name must contain letters or numbers.');

        throw_if(strlen($value) > 20, InvalidArgumentException::class, 'Normalized tag names may not exceed 20 characters.');

        return $value;
    }
}
