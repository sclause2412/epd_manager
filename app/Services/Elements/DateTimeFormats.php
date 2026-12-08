<?php

declare(strict_types=1);

namespace App\Services\Elements;

use Carbon\CarbonImmutable;
use RuntimeException;

final class DateTimeFormats
{
    public const VALUES = [
        'weekday' => 'Weekday',
        'date' => 'Date',
        'time' => 'Time',
        'datetime' => 'Date and time',
        'custom' => 'Custom',
    ];

    public const FORMATS = [
        'weekday' => ['l', 'D'],
        'date' => ['Y-m-d', 'd.m.Y', 'm/d/Y', 'd/m/Y', 'j. F Y', 'F j, Y', 'l, j. F Y', 'l, F j, Y'],
        'time' => ['H:i', 'H:i:s', 'g:i A', 'g:i:s A'],
        'datetime' => ['Y-m-d H:i', 'Y-m-d H:i:s', 'd.m.Y H:i', 'm/d/Y g:i A', 'j. F Y H:i', 'F j, Y g:i A', 'l, j. F Y H:i', 'l, F j, Y g:i A'],
        'custom' => ['Y-m-d H:i'],
    ];

    private const LEGACY_FORMATS = [
        'date' => ['j F Y'],
        'datetime' => ['j F Y H:i'],
    ];

    /** @return array<int, string> */
    public static function allowedFormats(string $value): array
    {
        return array_merge(self::FORMATS[$value] ?? [], self::LEGACY_FORMATS[$value] ?? []);
    }

    /** @return array<int, string> */
    public static function selectableFormats(string $value, mixed $selected): array
    {
        $formats = self::FORMATS[$value] ?? [];
        if (is_string($selected) && in_array($selected, self::LEGACY_FORMATS[$value] ?? [], true)) {
            $formats[] = $selected;
        }

        return $formats;
    }

    public static function format(CarbonImmutable $date, string $format, string $language): string
    {
        throw_unless(in_array($language, ['en', 'de', 'individual'], true), RuntimeException::class, 'Invalid content language.');

        if ($language !== 'de') {
            return $date->format($format);
        }

        $date = clone $date;
        $date->locale('de');
        $result = '';
        $length = strlen($format);
        for ($index = 0; $index < $length; $index++) {
            $character = $format[$index];
            if ($character === '\\') {
                $result .= $date->format(substr($format, $index, 2));
                $index++;
            } elseif (in_array($character, ['l', 'D', 'F', 'M'], true)) {
                $result .= $date->translatedFormat($character);
            } else {
                $result .= $date->format($character);
            }
        }

        return $result;
    }
}
