<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Exceptions\BaseRenderSizeExceeded;
use App\Models\Content;
use App\Models\LogicalColor;
use App\Support\ContentPalette;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class BaseContentRenderer
{
    private const MAX_BYTES = 50 * 1024 * 1024;

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        private readonly ContentLayoutRenderer $renderer,
        private readonly FinishedRasterizer $raster,
    ) {}

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function render(Content $content): Content
    {
        return $this->generateSnapshot($content, true, true)->content;
    }

    public function displaySnapshot(Content $content): BaseRenderSnapshot
    {
        return $this->generateSnapshot($content, true);
    }

    public function previewSnapshot(Content $content): BaseRenderSnapshot
    {
        return $this->generateSnapshot($content, false);
    }

    public function lastSuccessful(Content $content): ?BaseRenderSnapshot
    {
        $snapshot = $content->finished_render_snapshot;
        if (! is_string($content->finished_render_path) || ! is_string($content->finished_render_hash) || ! is_array($snapshot)) {
            return null;
        }
        $disk = Storage::disk();
        if (! $disk->exists($content->finished_render_path)) {
            return null;
        }
        $png = $disk->get($content->finished_render_path);
        throw_unless(is_string($png)
            && is_int($snapshot['width'] ?? null) && $snapshot['width'] > 0
            && is_int($snapshot['height'] ?? null) && $snapshot['height'] > 0
            && is_int($snapshot['rotation'] ?? null) && $snapshot['rotation'] >= 0
            && is_array($snapshot['palette'] ?? null), RuntimeException::class, 'The saved finished render is invalid.');
        $palette = [];
        foreach ($snapshot['palette'] as $id => $color) {
            throw_unless(is_string($id) && is_array($color)
                && is_string($color['name'] ?? null) && is_string($color['hex'] ?? null), RuntimeException::class, 'The saved finished render is invalid.');
            $palette[$id] = ['name' => $color['name'], 'hex' => $color['hex']];
        }
        $frozen = clone $content;
        $frozen->base_width = $snapshot['width'];
        $frozen->base_height = $snapshot['height'];
        $frozen->rotation = $snapshot['rotation'];

        return new BaseRenderSnapshot($frozen, $png, $palette, $content->finished_render_hash);
    }

    private function generateSnapshot(Content $content, bool $publish, bool $requireCurrent = false): BaseRenderSnapshot
    {
        $this->warnings = [];
        $generate = function () use ($content, $publish, $requireCurrent): BaseRenderSnapshot {
            if ($publish) {
                $content = Content::query()->findOrFail($content->id);
                throw_unless($content->active, RuntimeException::class, 'The content is inactive.');
            }
            $palette = FinishedContentRaster::orderedPalette(ContentPalette::forContent($content->id));
            $elements = $content->layout['elements'] ?? [];
            throw_unless(is_array($elements) && array_is_list($elements), RuntimeException::class, 'The content layout is invalid.');
            $renderedAt = now(config()->string('app.timezone'))->toImmutable();
            $images = [];
            $imageHashes = [];
            $missingImages = false;
            $resolvedElements = [];
            foreach ($elements as $index => $element) {
                throw_unless(is_array($element), RuntimeException::class, 'The content layout is invalid.');
                if (($element['enabled'] ?? true) === false) {
                    $resolvedElements[] = $element;

                    continue;
                }
                $type = $element['type'] ?? 'text';
                $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
                if ($type === 'datetime') {
                    $element['type'] = 'text';
                    $settings['text'] = $this->renderer->dateTimeElementText($settings, $renderedAt, $content->language);
                    $element['settings'] = $settings;
                } elseif ($type === 'image') {
                    $images[$index] = $this->renderer->resolveImage($settings, $content->id, $content->base_width, $content->base_height);
                    $imageHashes[$index] = $images[$index]['image'] === null ? null : hash('sha256', $images[$index]['image']);
                    $missingImages = $missingImages || $images[$index]['image'] === null;
                    if ($images[$index]['warning'] !== null) {
                        $this->warnings[] = $images[$index]['warning'];
                    }
                }
                $resolvedElements[] = $element;
            }
            $elements = $resolvedElements;
            $inputs = ['active', 'base_width', 'base_height', 'rotation', 'language', 'rendering_mode', 'layout'];
            $inputHash = hash('sha256', json_encode([
                'version' => 'finished-indexed-v2', 'content' => $content->only($inputs),
                'palette' => $palette, 'elements' => $elements, 'images' => $imageHashes,
            ], JSON_THROW_ON_ERROR));
            if ($publish && $inputHash === $content->finished_render_input_hash) {
                $saved = $this->lastSuccessful($content);
                if ($saved !== null) {
                    if ($content->rendering_mode === 'scheduled') {
                        $checked = Content::query()->whereKey($content->id)
                            ->where('active', true)
                            ->where('activation_generation', $content->activation_generation)
                            ->where('finished_render_input_hash', $inputHash)
                            ->update(['finished_render_checked_at' => now()]);
                        throw_unless($checked > 0, RuntimeException::class, 'The content changed while checking the finished rendering.');
                    }

                    return $saved;
                }
            }
            $previewKey = 'finished-preview:'.$content->id.':'.$inputHash;
            $cachedPreview = ! $publish ? Cache::get($previewKey) : null;
            $cachedPng = is_array($cachedPreview) ? ($cachedPreview['png'] ?? null) : $cachedPreview;
            $cachedHash = is_array($cachedPreview) ? ($cachedPreview['hash'] ?? null) : null;
            throw_if(is_array($cachedPreview) && (! is_string($cachedPng) || ! is_string($cachedHash) || preg_match('/\A[0-9a-f]{64}\z/', $cachedHash) !== 1), RuntimeException::class, 'The cached display preview is invalid.');
            $png = is_string($cachedPng) ? base64_decode($cachedPng, true) : null;
            throw_if(is_string($cachedPng) && (! is_string($png) || ! str_starts_with($png, "\x89PNG\r\n\x1a\n")), RuntimeException::class, 'The cached display preview is invalid.');
            $pixelIndices = null;
            if (! is_string($png)) {
                $rendered = $this->raster->renderWithPixelIndices($content, $elements, $palette, $images);
                $png = $rendered['png'];
                $pixelIndices = $rendered['pixelIndices'];
            }
            if (strlen($png) > self::MAX_BYTES) {
                Log::error('Finished rendering exceeds the size limit.', ['content_id' => $content->id, 'stage' => 'content', 'bytes' => strlen($png)]);
                throw new BaseRenderSizeExceeded('The finished rendering exceeds the 50 MB limit.');
            }
            if ($pixelIndices === null) {
                $indexed = imagecreatefromstring($png);
                throw_unless($indexed !== false && ! imageistruecolor($indexed), RuntimeException::class, 'The finished rendering has no indexed palette.');
                if ($cachedHash === null) {
                    $pixelIndices = '';
                    for ($y = 0; $y < $content->base_height; $y++) {
                        for ($x = 0; $x < $content->base_width; $x++) {
                            $pixel = imagecolorat($indexed, $x, $y);
                            throw_unless(is_int($pixel), RuntimeException::class, 'The finished rendering could not be read.');
                            $pixelIndices .= chr($pixel);
                        }
                    }
                }
            }
            $outputHash = $cachedHash;
            if ($outputHash === null) {
                $hash = hash_init('sha256');
                hash_update($hash, json_encode([$content->base_width, $content->base_height, $content->rotation, $palette], JSON_THROW_ON_ERROR));
                hash_update($hash, $pixelIndices);
                $outputHash = hash_final($hash);
            }
            if (! $publish && ! is_array($cachedPreview)) {
                throw_unless(Cache::put($previewKey, ['png' => base64_encode($png), 'hash' => $outputHash], now()->addMinutes(10)), RuntimeException::class, 'The display preview could not be cached.');
            }
            $result = new BaseRenderSnapshot($content, $png, $palette, $outputHash, $missingImages);
            if (! $publish) {
                return $result;
            }
            $path = 'finished-renders/'.$content->id.'/'.Str::uuid().'.png';
            $disk = Storage::disk();
            throw_unless($disk->put($path, $png), RuntimeException::class, 'The finished rendering could not be stored.');
            try {
                $published = DB::transaction(function () use ($content, $inputs, $palette, $path, $outputHash, $inputHash): bool {
                    LogicalColor::query()->whereIn('id', array_keys($palette))->orderBy('id')->lockForUpdate()->get();
                    $current = Content::query()->lockForUpdate()->findOrFail($content->id);
                    throw_unless($current->active && $current->activation_generation === $content->activation_generation, RuntimeException::class, 'The content status changed during rendering.');
                    if ($current->only($inputs) !== $content->only($inputs)
                        || FinishedContentRaster::orderedPalette(ContentPalette::forContent($content->id)) !== $palette) {
                        return false;
                    }
                    $previousPath = $current->finished_render_path;
                    $current->finished_render_path = $path;
                    $current->finished_render_hash = $outputHash;
                    $current->finished_render_input_hash = $inputHash;
                    $current->finished_rendered_at = now();
                    $current->finished_render_checked_at = now();
                    $current->finished_render_snapshot = [
                        'width' => $content->base_width, 'height' => $content->base_height,
                        'rotation' => $content->rotation, 'palette' => $palette,
                    ];
                    $current->save();
                    if (is_string($previousPath)) {
                        DB::afterCommit(fn () => report_unless(Storage::disk()->delete($previousPath), new RuntimeException('The previous finished rendering could not be removed.')));
                    }

                    return true;
                });
            } catch (Throwable $exception) {
                report_unless($disk->delete($path), new RuntimeException('The unpublished finished rendering could not be removed.'));
                throw $exception;
            }
            if (! $published) {
                report_unless($disk->delete($path), new RuntimeException('The unpublished finished rendering could not be removed.'));
                throw_if($requireCurrent, RuntimeException::class, 'The content changed while its rendering was being generated.');
            }

            return $result;
        };
        $result = $publish ? Cache::lock('finished-render:'.$content->id, 3600)->block(30, $generate) : $generate();
        throw_unless($result instanceof BaseRenderSnapshot, RuntimeException::class, 'The finished rendering could not be generated.');

        return $result;
    }
}
