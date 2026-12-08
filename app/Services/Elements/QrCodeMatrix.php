<?php

declare(strict_types=1);

namespace App\Services\Elements;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\ByteMatrix;
use BaconQrCode\Encoder\Encoder;
use RuntimeException;

final class QrCodeMatrix
{
    public const MAX_VALUE_BYTES = 2000;

    public static function supportsValue(string $value): bool
    {
        return strlen($value) <= self::MAX_VALUE_BYTES && preg_match('//u', $value) === 1;
    }

    public static function fromValue(string $value): ByteMatrix
    {
        throw_unless(self::supportsValue($value), RuntimeException::class, 'Invalid QR code content.');

        return Encoder::encode($value, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
    }
}
