<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Exceptions\BaseRenderSizeExceeded;
use App\Models\Content;
use App\Services\Elements\BarcodePattern;
use App\Services\Elements\QrCodePayload;
use App\Services\Rendering\Raster\RasterImage;
use App\Services\Rendering\Raster\RasterPainter;
use App\Support\LogicalColors;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** @phpstan-import-type DisplayLayer from DisplayBarcodeComposer */
final class BaseContentRenderer
{
    private const MAX_BYTES = 50 * 1024 * 1024;

    private const CODE_COMPOSITION_VERSION = 'element-dithering-v1';

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        private readonly ContentLayoutRenderer $renderer,
        private readonly RasterPainter $painter,
    ) {}

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function render(Content $content): Content
    {
        return $this->generateSnapshot($content, requireCurrent: true)->content;
    }

    public function displaySnapshot(Content $content): BaseRenderSnapshot
    {
        return $this->generateSnapshot($content, requireCurrent: false);
    }

    public function previewSnapshot(Content $content): BaseRenderSnapshot
    {
        return $this->generateSnapshot($content, requireCurrent: false, publish: false);
    }

    private function generateSnapshot(Content $content, bool $requireCurrent, bool $publish = true): BaseRenderSnapshot
    {
        $this->warnings = [];

        $generate = function () use ($content, $requireCurrent, $publish): BaseRenderSnapshot {
            if ($publish) {
                $content = Content::query()->findOrFail($content->id);
            }
            $elements = $content->layout['elements'] ?? [];
            throw_unless(is_array($elements), RuntimeException::class, 'The saved layout is invalid.');

            $normalElements = [];
            $codes = [];
            $resolvedImages = [];
            $imageIdentities = [];
            $displayOrder = [];
            $renderedAt = now(config()->string('app.timezone'))->toImmutable();
            foreach ($elements as $index => $element) {
                throw_unless(is_array($element), RuntimeException::class, 'The saved layout is invalid.');
                if (($element['enabled'] ?? true) === false) {
                    continue;
                }

                $type = $element['type'] ?? 'text';
                throw_unless(is_string($type) && in_array($type, ['text', 'datetime', 'image', 'shape', 'icon', 'qr', 'barcode', 'weather', 'news', 'calendar', 'chart'], true), RuntimeException::class, 'The saved layout contains an unsupported element.');
                if (in_array($type, ['qr', 'barcode'], true)) {
                    $code = $this->codeIdentity($element, $index);
                    if ($code !== null) {
                        $codes[] = $code;
                        $displayOrder[] = $element;
                    }

                    continue;
                }
                throw_if(in_array($type, ['weather', 'news', 'calendar', 'chart'], true), RuntimeException::class, 'This content contains an element that is not available for base rendering yet.');
                $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
                if ($type === 'datetime') {
                    $element['type'] = 'text';
                    $element['settings'] = [
                        'text' => $this->renderer->dateTimeElementText($settings, $renderedAt, $content->language),
                        'dithering' => $settings['dithering'] ?? 'none',
                    ];
                } elseif ($type === 'image') {
                    $image = $this->renderer->resolveImage($settings, $content->id, $content->base_width, $content->base_height);
                    $resolvedImages[count($normalElements)] = $image;
                    $imageIdentities[] = $image['image'] === null ? null : hash('sha256', $image['image']);
                    if ($image['warning'] !== null) {
                        $this->warnings[] = $image['warning'];
                    }
                }
                $displayOrder[] = count($normalElements);
                $normalElements[] = $element;
            }

            $inputHash = hash('sha256', json_encode([
                'code_composition' => self::CODE_COMPOSITION_VERSION,
                'width' => $content->base_width,
                'height' => $content->base_height,
                'rotation' => $content->rotation,
                'language' => $content->language,
                'elements' => $normalElements,
                'codes' => $codes,
                'images' => $imageIdentities,
            ], JSON_THROW_ON_ERROR));
            $disk = Storage::disk();
            if ($publish && $inputHash === $content->base_render_input_hash
                && is_string($content->base_render_hash) && is_string($content->base_render_path)
                && $disk->exists($content->base_render_path)
                && $disk->exists($content->base_render_path.'.layers.json')
            ) {
                $png = $disk->get($content->base_render_path);
                $layersJson = $disk->get($content->base_render_path.'.layers.json');
                throw_unless(is_string($png) && is_string($layersJson), RuntimeException::class, 'The saved base render snapshot could not be read.');

                return new BaseRenderSnapshot($content, $png, DisplayBarcodeComposer::decodeLayers($layersJson), $content->base_render_hash);
            }

            $png = $this->renderer->render(
                $normalElements,
                $content->base_width,
                $content->base_height,
                language: $content->language,
                contentId: $content->id,
                resolvedImages: $resolvedImages,
            );
            $this->warnings = $this->renderer->imageWarnings();
            $layers = $this->displayLayers($displayOrder, $normalElements, $resolvedImages, $content);
            $layersJson = json_encode($layers, JSON_THROW_ON_ERROR);
            $size = max(strlen($png), strlen($layersJson));
            if ($size > self::MAX_BYTES) {
                Log::error('Base rendering exceeds the size limit.', ['content_id' => $content->id, 'stage' => 'base', 'bytes' => $size]);
                throw new BaseRenderSizeExceeded('The base rendering exceeds the 50 MB limit.');
            }
            $image = $this->painter->readBinary($png);
            $hash = $this->contentHash($image, $codes, $content->rotation, $layers);

            if (! $publish) {
                $previewElements = [];
                $previewImages = [];
                foreach ($displayOrder as $entry) {
                    if (is_int($entry) && isset($resolvedImages[$entry])) {
                        $previewImages[count($previewElements)] = $resolvedImages[$entry];
                    }
                    $previewElements[] = is_int($entry) ? $normalElements[$entry] : $entry;
                }
                $previewPng = $this->renderer->render(
                    $previewElements, $content->base_width, $content->base_height,
                    language: $content->language, contentId: $content->id, resolvedImages: $previewImages,
                );

                return new BaseRenderSnapshot($content, $png, $layers, $hash, $previewPng, $this->renderer->hasMissingImages());
            }

            $path = 'base-renders/'.$content->id.'/'.Str::uuid().'.png';
            try {
                throw_unless($disk->put($path, $png), RuntimeException::class, 'The base rendering could not be stored.');
                throw_unless($disk->put($path.'.layers.json', $layersJson), RuntimeException::class, 'The display layers could not be stored.');
                $published = DB::transaction(function () use ($content, $hash, $inputHash, $path, $disk, $requireCurrent): ?Content {
                    $current = Content::query()->lockForUpdate()->findOrFail($content->id);
                    throw_unless($current->active === $content->active, RuntimeException::class, 'The content status changed while its base rendering was being generated.');
                    $inputs = ['active', 'base_width', 'base_height', 'rotation', 'language', 'rendering_mode', 'layout'];
                    if ($current->only($inputs) !== $content->only($inputs)) {
                        throw_if($requireCurrent, RuntimeException::class, 'The content changed while its base rendering was being generated.');

                        return null;
                    }
                    $content = $current;
                    if ($hash === $content->base_render_hash && is_string($content->base_render_path)
                        && $disk->exists($content->base_render_path) && $disk->exists($content->base_render_path.'.layers.json')) {
                        $content->base_render_input_hash = $inputHash;
                        $content->save();

                        return $content;
                    }

                    $previousPath = $content->base_render_path;
                    $content->base_render_path = $path;
                    $content->base_render_hash = $hash;
                    $content->base_render_input_hash = $inputHash;
                    $content->base_rendered_at = now();
                    $content->save();
                    DB::afterCommit(function () use ($disk, $previousPath): void {
                        if (is_string($previousPath)) {
                            report_unless($disk->delete([$previousPath, $previousPath.'.layers.json']), new RuntimeException('The previous base rendering could not be removed.'));
                        }
                    });

                    return $content;
                });
            } catch (Throwable $exception) {
                if (! Content::query()->where('base_render_path', $path)->exists()) {
                    report_unless($disk->delete([$path, $path.'.layers.json']), new RuntimeException('The unpublished base rendering could not be removed.'));
                }
                throw $exception;
            }
            if ($published?->base_render_path !== $path) {
                report_unless($disk->delete([$path, $path.'.layers.json']), new RuntimeException('The unpublished base rendering could not be removed.'));
            }

            return new BaseRenderSnapshot($requireCurrent ? ($published ?? $content) : $content, $png, $layers, $hash);
        };
        $result = $publish
            ? Cache::lock('base-render:'.$content->id, 3600)->block(30, $generate)
            : $generate();
        throw_unless($result instanceof BaseRenderSnapshot, RuntimeException::class, 'The base rendering could not be generated.');

        return $result;
    }

    /**
     * @param  list<int|array<array-key, mixed>>  $order
     * @param  list<array<array-key, mixed>>  $elements
     * @param  array<int, array{image: ?string, warning: ?string}>  $images
     * @return list<DisplayLayer>
     */
    private function displayLayers(array $order, array $elements, array $images, Content $content): array
    {
        $layers = [];
        foreach ($order as $entry) {
            if (is_array($entry)) {
                $codeType = $entry['type'] ?? null;
                throw_unless(is_string($codeType) && in_array($codeType, ['barcode', 'qr'], true), RuntimeException::class, 'The saved display code layer is invalid.');
                $layers[] = ['type' => $codeType, 'element' => $entry];

                continue;
            }
            $element = $elements[$entry];
            $type = $element['type'] ?? 'text';
            throw_unless(is_string($type), RuntimeException::class, 'The display element type is invalid.');
            $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
            $style = is_array($element['style'] ?? null) ? $element['style'] : [];
            $line = $type === 'shape' && ($settings['shape'] ?? 'rectangle') === 'line';
            $method = $settings['dithering'] ?? (in_array($type, ['text', 'icon'], true) ? 'none' : 'blue-noise');
            $color = $line ? ($settings['stroke_color'] ?? '#000000') : ($style['color'] ?? '#000000');
            $paletteMode = $type === 'image' ? ($settings['palette_mode'] ?? 'all') : 'all';
            $paletteColor = $type === 'image' ? ($settings['palette_color'] ?? '#000000') : '#000000';
            $strokeColor = $settings['stroke_color'] ?? '#000000';
            $strokeWidth = $settings['stroke_width'] ?? 1;
            throw_unless(is_string($method) && is_string($color) && is_string($paletteMode)
                && is_string($paletteColor) && is_string($strokeColor) && is_numeric($strokeWidth),
                RuntimeException::class, 'The display element color settings are invalid.');
            $policy = [
                'kind' => $line ? 'stroke' : $type,
                'method' => $line ? 'none' : $method,
                'color' => $color,
                'palette_mode' => $paletteMode,
                'palette_color' => $paletteColor,
            ];
            $fillElement = $element;
            if ($type === 'shape' && ! $line) {
                $fillElement['settings'] = array_merge($settings, ['stroke_width' => 0]);
            }
            $layers[] = ['type' => 'raster', 'png' => base64_encode($this->renderer->render(
                [$fillElement], $content->base_width, $content->base_height,
                language: $content->language, contentId: $content->id,
                resolvedImages: isset($images[$entry]) ? [$images[$entry]] : [], transparent: true,
            )), 'policy' => $policy];
            if ($type === 'shape' && ! $line && (float) $strokeWidth > 0) {
                $strokeElement = $element;
                $strokeElement['settings'] = array_merge($settings, ['fill_type' => 'none']);
                $layers[] = ['type' => 'raster', 'png' => base64_encode($this->renderer->render(
                    [$strokeElement], $content->base_width, $content->base_height,
                    language: $content->language, contentId: $content->id, transparent: true,
                )), 'policy' => [
                    'kind' => 'stroke',
                    'method' => 'none',
                    'color' => $strokeColor,
                    'palette_mode' => 'all',
                    'palette_color' => '#000000',
                ]];
            }
        }

        return $layers;
    }

    /**
     * @param  array<array-key, mixed>  $element
     * @return array<string, mixed>|null
     */
    private function codeIdentity(array $element, int|string $index): ?array
    {
        $type = $element['type'];
        $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
        $style = is_array($element['style'] ?? null) ? $element['style'] : [];
        if ($type === 'qr') {
            $value = QrCodePayload::make($settings);
            if ($value === '') {
                return null;
            }
            $color = $settings['color'] ?? '#000000';
            throw_unless(is_string($color), RuntimeException::class, 'Invalid QR code color.');
            $data = [
                'value' => $value,
                'color' => LogicalColors::toHex($color),
                'inverted' => $settings['inverted'] ?? false,
            ];
        } else {
            $value = $settings['value'] ?? '';
            $format = $settings['format'] ?? 'code128';
            throw_unless(is_string($value) && is_string($format), RuntimeException::class, 'Invalid barcode data.');
            $value = BarcodePattern::humanReadableValue($value, $format);
            if ($value === '') {
                return null;
            }
            $color = $style['color'] ?? '#000000';
            throw_unless(is_string($color), RuntimeException::class, 'Invalid barcode color.');
            $data = [
                'value' => $value,
                'format' => $format,
                'color' => LogicalColors::toHex($color),
                'show_text' => $settings['show_text'] ?? true,
            ];
        }

        return [
            'order' => $index,
            'type' => $type,
            'x' => $element['x'] ?? 0,
            'y' => $element['y'] ?? 0,
            'width' => $element['width'] ?? 160,
            'height' => $element['height'] ?? 48,
            'anchor' => $element['anchor'] ?? 'top-left',
            'rotation' => $element['rotation'] ?? 0,
            'data' => $data,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $codes
     * @param  list<DisplayLayer>  $layers
     */
    private function contentHash(RasterImage $image, array $codes, int $rotation, array $layers): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, pack('NN', $image->width(), $image->height()));
        for ($y = 0; $y < $image->height(); $y++) {
            $row = '';
            for ($x = 0; $x < $image->width(); $x++) {
                $rgb = $image->rgb($x, $y);
                $row .= chr(($rgb >> 16) & 255).chr(($rgb >> 8) & 255).chr($rgb & 255);
            }
            hash_update($hash, $row);
        }
        hash_update($hash, json_encode(['rotation' => $rotation, 'codes' => $codes], JSON_THROW_ON_ERROR));
        hash_update($hash, json_encode(array_map(
            static fn (array $layer): array => $layer['type'] === 'raster'
                ? ['type' => 'raster', 'png' => $layer['png'], 'policy' => $layer['policy'] ?? null]
                : ['type' => $layer['type']],
            $layers,
        ), JSON_THROW_ON_ERROR));

        return hash_final($hash);
    }
}
