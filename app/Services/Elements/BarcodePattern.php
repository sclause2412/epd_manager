<?php

declare(strict_types=1);

namespace App\Services\Elements;

use Illuminate\Validation\ValidationException;

final class BarcodePattern
{
    private const CODE128_PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232',
    ];

    private const EAN13_PARITY = [
        'LLLLLL',
        'LLGLGG',
        'LLGGLG',
        'LLGGGL',
        'LGLLGG',
        'LGGLLG',
        'LGGGLL',
        'LGLGLG',
        'LGLGGL',
        'LGGLGL',
    ];

    private const EAN_LEFT_PATTERNS = [
        '0001101', '0011001', '0010011', '0111101', '0100011',
        '0110001', '0101111', '0111011', '0110111', '0001011',
    ];

    private const EAN13_MIDDLE_PATTERNS = [
        '0100111', '0110011', '0011011', '0100001', '0011101',
        '0111001', '0000101', '0010001', '0001001', '0010111',
    ];

    private const EAN_RIGHT_PATTERNS = [
        '1110010', '1100110', '1101100', '1000010', '1011100',
        '1001110', '1010000', '1000100', '1001000', '1110100',
    ];

    /**
     * Returns a one-dimensional bit pattern including the required quiet zone.
     */
    public static function encode(string $value, string $format): string
    {
        $value = self::humanReadableValue($value, $format);
        if ($value === '') {
            return '';
        }

        return match ($format) {
            'code128' => self::code128($value),
            'ean', 'ean13' => strlen($value) === 8 ? self::ean8($value) : self::ean13($value),
            default => throw ValidationException::withMessages(['format' => __('Select a supported barcode format.')]),
        };
    }

    public static function humanReadableValue(string $value, string $format): string
    {
        if (! in_array($format, ['code128', 'ean', 'ean13'], true)) {
            throw ValidationException::withMessages(['format' => __('Select a supported barcode format.')]);
        }

        if ($value === '') {
            return '';
        }

        if (strlen($value) > 2000) {
            throw ValidationException::withMessages(['value' => __('Barcode value must not exceed 2000 bytes.')]);
        }

        if ($format === 'code128') {
            self::validateCode128($value);

            return $value;
        }

        return self::normalizeEan($value);
    }

    /**
     * @return list<array{int, int}>
     */
    public static function guardRanges(string $value, string $format): array
    {
        if (! in_array($format, ['ean', 'ean13'], true)) {
            return [];
        }

        $value = self::humanReadableValue($value, $format);
        if ($value === '') {
            return [];
        }

        $quietZone = strlen($value) === 8 ? 7 : 11;
        $middleGuard = strlen($value) === 8 ? 31 : 45;
        $endGuard = strlen($value) === 8 ? 64 : 92;

        return [
            [$quietZone, $quietZone + 2],
            [$quietZone + $middleGuard, $quietZone + $middleGuard + 4],
            [$quietZone + $endGuard, $quietZone + $endGuard + 2],
        ];
    }

    private static function code128(string $value): string
    {
        $codes = [104];
        foreach (str_split($value) as $character) {
            $codes[] = ord($character) - 32;
        }

        $checksum = $codes[0];
        foreach (array_slice($codes, 1) as $index => $code) {
            $checksum += $code * ($index + 1);
        }
        $codes[] = $checksum % 103;

        $pattern = '';
        foreach ($codes as $code) {
            $pattern .= self::widthsToModules(self::CODE128_PATTERNS[$code]);
        }
        $pattern .= self::widthsToModules('2331112');

        return str_repeat('0', 10).$pattern.str_repeat('0', 10);
    }

    private static function validateCode128(string $value): void
    {
        if (preg_match('/\A[\x20-\x7E]+\z/', $value) !== 1) {
            throw ValidationException::withMessages(['value' => __('Code 128 supports printable ASCII characters only.')]);
        }
    }

    private static function normalizeEan(string $value): string
    {
        if (preg_match('/\A(?:\d{7,8}|\d{12,13})\z/', $value) !== 1) {
            throw ValidationException::withMessages(['value' => __('EAN accepts 7 or 8 digits for EAN-8, or 12 or 13 digits for EAN-13.')]);
        }

        $dataLength = in_array(strlen($value), [7, 8], true) ? 7 : 12;
        $checkDigit = self::eanCheckDigit(substr($value, 0, $dataLength));
        if (strlen($value) === $dataLength + 1 && (int) $value[$dataLength] !== $checkDigit) {
            throw ValidationException::withMessages(['value' => __('The EAN check digit is invalid.')]);
        }

        return strlen($value) === $dataLength ? $value.(string) $checkDigit : $value;
    }

    private static function ean8(string $value): string
    {
        $pattern = '101';
        foreach (str_split(substr($value, 0, 4)) as $digit) {
            $pattern .= self::EAN_LEFT_PATTERNS[(int) $digit];
        }
        $pattern .= '01010';
        foreach (str_split(substr($value, 4, 4)) as $digit) {
            $pattern .= self::EAN_RIGHT_PATTERNS[(int) $digit];
        }
        $pattern .= '101';

        return str_repeat('0', 7).$pattern.str_repeat('0', 7);
    }

    private static function ean13(string $value): string
    {
        $firstDigit = (int) $value[0];
        $pattern = '101';
        foreach (str_split(substr($value, 1, 6)) as $index => $digit) {
            $patterns = self::EAN13_PARITY[$firstDigit][$index] === 'L'
                ? self::EAN_LEFT_PATTERNS
                : self::EAN13_MIDDLE_PATTERNS;
            $pattern .= $patterns[(int) $digit];
        }
        $pattern .= '01010';
        foreach (str_split(substr($value, 7, 6)) as $digit) {
            $pattern .= self::EAN_RIGHT_PATTERNS[(int) $digit];
        }
        $pattern .= '101';

        return str_repeat('0', 11).$pattern.str_repeat('0', 11);
    }

    private static function eanCheckDigit(string $digits): int
    {
        $sum = 0;
        $lastIndex = strlen($digits) - 1;
        for ($index = 0; $index <= $lastIndex; $index++) {
            $weight = ($lastIndex - $index) % 2 === 0 ? 3 : 1;
            $sum += (int) $digits[$index] * $weight;
        }

        return (10 - ($sum % 10)) % 10;
    }

    private static function widthsToModules(string $widths): string
    {
        $modules = '';
        $isBar = true;
        foreach (str_split($widths) as $width) {
            $modules .= str_repeat($isBar ? '1' : '0', (int) $width);
            $isBar = ! $isBar;
        }

        return $modules;
    }
}
