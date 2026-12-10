<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ContentSeeder extends Seeder
{
    /**
     * @return list<array{id: string, content_id: int, layout: string, ...}>
     */
    public static function fixtures(): array
    {
        $json = file_get_contents(__DIR__.'/contents.json');
        throw_if($json === false, RuntimeException::class, 'Unable to read content seed data.');

        $contents = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        throw_unless(is_array($contents) && array_is_list($contents), RuntimeException::class, 'Invalid content seed data.');

        $fixtures = [];
        foreach ($contents as $content) {
            throw_unless(is_array($content) && is_string($content['id'] ?? null)
                && is_int($content['content_id'] ?? null) && is_string($content['layout'] ?? null), RuntimeException::class, 'Invalid content seed data.');
            $fixtures[] = $content;
        }

        return $fixtures;
    }

    public function run(): void
    {
        $colorIds = DB::table('logical_colors')->whereIn('name', ['black', 'white', 'red'])->pluck('id', 'name');
        throw_unless($colorIds->count() === 3, RuntimeException::class, 'Seed black, white and red logical colors first.');
        $colors = ['#000000' => $colorIds['black'], '#FFFFFF' => $colorIds['white'], '#FF0000' => $colorIds['red']];

        foreach (self::fixtures() as $content) {
            if (! DB::table('contents')->where('id', $content['id'])->exists()) {
                $layout = json_decode($content['layout'], true, 512, JSON_THROW_ON_ERROR);
                throw_unless(is_array($layout) && is_array($layout['elements'] ?? null), RuntimeException::class, 'Invalid content seed layout.');
                foreach ($layout['elements'] as &$element) {
                    throw_unless(is_array($element), RuntimeException::class, 'Invalid content seed element.');
                    foreach (['style' => ['color'], 'settings' => ['color', 'palette_color', 'stroke_color', 'fill_color', 'fill_color_2']] as $group => $fields) {
                        if (! isset($element[$group])) {
                            continue;
                        }
                        throw_unless(is_array($element[$group]), RuntimeException::class, 'Invalid content seed element settings.');
                        foreach ($fields as $field) {
                            if (isset($element[$group][$field])) {
                                throw_unless(is_string($element[$group][$field]), RuntimeException::class, 'Invalid seeded element color.');
                                $hex = strtoupper($element[$group][$field]);
                                throw_unless(isset($colors[$hex]), RuntimeException::class, 'A seeded element uses an unknown color.');
                                $element[$group][$field] = $colors[$hex];
                            }
                        }
                    }
                }
                unset($element);
                $content['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
                DB::table('contents')->insert([...$content, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
