<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\LogicalColor;
use App\Services\Rendering\Colors\DisplayPalette;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ContentPalette
{
    public const PLACEHOLDER_TYPES = ['weather', 'news', 'calendar', 'chart'];

    private const COLOR_FIELDS = [
        'style' => ['color'],
        'settings' => ['color', 'palette_color', 'stroke_color', 'fill_color', 'fill_color_2'],
    ];

    /**
     * @return array<string, array{name: string, hex: string}>
     */
    public static function forContent(string $contentId): array
    {
        $assignedIds = DB::table('content_logical_color')
            ->where('content_id', $contentId)
            ->pluck('logical_color_id');

        return LogicalColor::query()->orderBy('name')->orderBy('id')->get()
            ->filter(fn (LogicalColor $color): bool => $assignedIds->contains($color->id) || strtolower(trim($color->name)) === 'white')
            ->mapWithKeys(fn (LogicalColor $color): array => [$color->id => ['name' => $color->name, 'hex' => $color->reference_hex]])
            ->all();
    }

    /**
     * @param  array<int, mixed>  $elements
     * @param  array<string, array{name: string, hex: string}>  $palette
     * @return array<int, array<array-key, mixed>>
     */
    public static function resolveElements(array $elements, array $palette): array
    {
        $resolved = [];
        foreach ($elements as $index => $element) {
            throw_unless(is_array($element), RuntimeException::class, 'Invalid content element.');
            if (in_array($element['type'] ?? null, self::PLACEHOLDER_TYPES, true)) {
                $element['placeholder_color'] = $palette[self::placeholderColorId($palette)]['hex'];
            }
            foreach (self::COLOR_FIELDS as $group => $fields) {
                if (! isset($element[$group])) {
                    continue;
                }
                throw_unless(is_array($element[$group]), RuntimeException::class, 'Invalid element color settings.');
                foreach ($fields as $field) {
                    if (! array_key_exists($field, $element[$group])) {
                        continue;
                    }
                    $id = $element[$group][$field];
                    throw_unless(is_string($id) && isset($palette[$id]), RuntimeException::class, 'An element color is not assigned to this content.');
                    $element[$group][$field] = $palette[$id]['hex'];
                }
            }
            $resolved[$index] = $element;
        }

        return $resolved;
    }

    /** @param array<string, array{name: string, hex: string}> $palette */
    public static function placeholderColorId(array $palette): string
    {
        $colors = array_filter($palette, static fn (array $color): bool => strtolower(trim($color['name'])) !== 'white');
        throw_if($colors === [], RuntimeException::class, 'The content has no assigned placeholder color.');
        $ids = array_keys($colors);
        $displayPalette = new DisplayPalette(array_column(array_values($colors), 'hex'));

        return $ids[$displayPalette->nearest(0)];
    }

    /**
     * @param  array<array-key, mixed>  $elements
     * @return list<string>
     */
    public static function usedColorIds(array $elements): array
    {
        $ids = [];
        foreach ($elements as $element) {
            throw_unless(is_array($element), RuntimeException::class, 'Invalid content element.');
            foreach (self::COLOR_FIELDS as $group => $fields) {
                if (! isset($element[$group])) {
                    continue;
                }
                throw_unless(is_array($element[$group]), RuntimeException::class, 'Invalid element color settings.');
                foreach ($fields as $field) {
                    if (isset($element[$group][$field])) {
                        throw_unless(is_string($element[$group][$field]), RuntimeException::class, 'Invalid element color.');
                        $ids[] = $element[$group][$field];
                    }
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
