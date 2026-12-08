<?php

declare(strict_types=1);

namespace App\Services\Fonts;

use RuntimeException;

final class LucideFont
{
    /** @var array<string, int>|null */
    private static ?array $codepoints = null;

    /** @return array<int, string> */
    public static function names(): array
    {
        return array_keys(self::codepoints());
    }

    public static function character(string $name): string
    {
        $codepoint = self::codepoints()[$name] ?? null;
        throw_unless(is_int($codepoint), RuntimeException::class, 'Unknown Lucide icon: '.$name);

        return mb_chr($codepoint, 'UTF-8');
    }

    public static function path(): string
    {
        return self::directory().'/lucide.ttf';
    }

    private static function directory(): string
    {
        $package = base_path('node_modules/lucide-static');

        return is_dir($package)
            ? $package.'/font'
            : resource_path('fonts/lucide-generated');
    }

    /** @return array<string, int> */
    private static function codepoints(): array
    {
        if (self::$codepoints === null) {
            $json = file_get_contents(self::directory().'/codepoints.json');
            throw_unless(is_string($json), RuntimeException::class, 'Could not read the Lucide icon catalog.');
            $codepoints = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            throw_unless(is_array($codepoints), RuntimeException::class, 'Invalid Lucide icon catalog.');
            foreach ($codepoints as $name => $codepoint) {
                throw_unless(is_string($name) && is_int($codepoint), RuntimeException::class, 'Invalid Lucide icon catalog.');
            }
            self::$codepoints = $codepoints;
        }

        return self::$codepoints;
    }
}
