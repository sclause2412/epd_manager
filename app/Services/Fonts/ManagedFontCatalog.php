<?php

declare(strict_types=1);

namespace App\Services\Fonts;

use InvalidArgumentException;
use RuntimeException;

final class ManagedFontCatalog
{
    private const FAMILIES = [
        'lato' => ['label' => 'Lato', 'directory' => 'lato', 'file' => 'Lato'],
        'tinos' => ['label' => 'Tinos', 'directory' => 'tinos', 'file' => 'Tinos'],
        'cousine' => ['label' => 'Cousine', 'directory' => 'cousine', 'file' => 'Cousine'],
    ];

    private const LEGACY_FAMILIES = [
        'sans-serif' => 'lato',
        'serif' => 'tinos',
        'monospace' => 'cousine',
    ];

    /**
     * @return array<string, string>
     */
    public static function families(): array
    {
        return array_map(
            static fn (array $family): string => $family['label'],
            self::FAMILIES,
        );
    }

    public static function path(string $family, bool $bold, bool $italic): string
    {
        $family = self::normalize($family);
        $font = self::FAMILIES[$family] ?? throw new InvalidArgumentException('Unsupported font family.');
        $variant = match (true) {
            $bold && $italic => 'BoldItalic',
            $bold => 'Bold',
            $italic => 'Italic',
            default => 'Regular',
        };
        $path = resource_path('fonts/'.$font['directory'].'/'.$font['file'].'-'.$variant.'.ttf');

        throw_unless(is_file($path), RuntimeException::class, 'A managed font file is missing.');

        return $path;
    }

    public static function normalize(string $family): string
    {
        return self::LEGACY_FAMILIES[$family] ?? $family;
    }
}
