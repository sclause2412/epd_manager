<?php

declare(strict_types=1);

namespace App\Services\Display;

use App\Exceptions\DisplayDimensionsIncompatible;
use App\Exceptions\DisplayRenderSizeExceeded;
use App\Models\Content;
use App\Models\DisplayVariant;
use App\Services\Epd2\DisplayRasterEncoder;
use App\Services\Epd2\Epd2Encoder;
use App\Services\Epd2\ImageProcessor;
use App\Services\Rendering\BaseContentRenderer;
use App\Support\ContentDimensionValidator;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class DisplayVariantCache
{
    private bool $checkedBase = false;

    public function __construct(
        private readonly BaseContentRenderer $baseRenderer,
        private readonly DisplayRasterEncoder $encoder,
    ) {}

    /**
     * @param  list<string>  $names
     * @param  list<string|null>  $colors
     */
    public static function requestKey(string $contentId, int $width, int $height, array $names, array $colors, int $version = 1): string
    {
        return hash('sha256', json_encode([$contentId, $width, $height, $names, $colors, $version], JSON_THROW_ON_ERROR));
    }

    public static function invalidate(string $contentId): void
    {
        $paths = DisplayVariant::query()->where('content_id', $contentId)->get(['path'])
            ->map(static fn (DisplayVariant $variant): string => $variant->path)
            ->all();
        DisplayVariant::query()->where('content_id', $contentId)->delete();
        self::removeUnreferencedFiles(array_values($paths));
    }

    public static function remove(DisplayVariant $variant): void
    {
        $path = $variant->path;
        $variant->delete();
        self::removeUnreferencedFiles([$path]);
    }

    /**
     * @param  list<string>  $paths
     */
    public static function removeUnreferencedFiles(array $paths): void
    {
        DB::afterCommit(function () use ($paths): void {
            foreach (array_unique($paths) as $path) {
                if (DisplayVariant::query()->where('path', $path)->exists()) {
                    continue;
                }

                report_unless(Storage::disk()->delete($path), new RuntimeException('An unreferenced display variant could not be removed.'));
            }
        });
    }

    /**
     * @param  list<string>  $names
     * @param  list<string|null>  $colors
     */
    public function generate(Content $content, int $width, int $height, array $names, array $colors, int $version = 1): DisplayVariant
    {
        throw_unless(in_array($version, [1, 2], true), RuntimeException::class, 'Invalid EPD2 format version.');
        $this->checkedBase = false;
        $size = ImageProcessor::totalSize($width, $height, count($colors));
        if ($size > Epd2Encoder::MAX_BYTES) {
            Log::error('Display rendering exceeds the size limit.', ['content_id' => $content->id, 'stage' => 'display', 'bytes' => $size]);
            throw new DisplayRenderSizeExceeded('The display rendering exceeds the 50 MB limit.');
        }
        $requestKey = self::requestKey($content->id, $width, $height, $names, $colors, $version);

        $result = Cache::lock('display-variant:'.$requestKey, 3600)->block(30, function () use ($content, $width, $height, $names, $colors, $version): DisplayVariant {
            $content = Content::query()->findOrFail($content->id);
            throw_unless(in_array($content->rendering_mode, ['live', 'scheduled'], true), RuntimeException::class, 'The content rendering mode is invalid.');
            if ($content->rendering_mode === 'live' || ! is_string($content->base_render_hash)
                || ! is_string($content->base_render_path) || ! Storage::disk()->exists($content->base_render_path)) {
                $content = $this->baseRenderer->render($content);
                $this->checkedBase = true;
            }
            $publishedPath = null;
            /** @var Lock|null $bodyLock */
            $bodyLock = null;
            $bodyLockAcquired = false;
            try {
                return DB::transaction(function () use ($content, $width, $height, $names, $colors, $version, &$publishedPath, &$bodyLock, &$bodyLockAcquired): DisplayVariant {
                    $content = Content::query()->lockForUpdate()->findOrFail($content->id);
                    throw_unless($content->active, RuntimeException::class, 'The content is inactive.');
                    throw_unless(ContentDimensionValidator::isCompatible(
                        $content->base_width, $content->base_height,
                        $content->allowed_width_min, $content->allowed_width_max,
                        $content->allowed_height_min, $content->allowed_height_max,
                        $content->aspect_ratio, (float) $content->aspect_ratio_tolerance,
                        $width, $height, $content->rotation,
                    ), DisplayDimensionsIncompatible::class, 'The display dimensions are incompatible with this content.');
                    throw_unless(in_array($content->dithering, ['ordered', 'none'], true), RuntimeException::class, 'The content dithering setting is invalid.');
                    throw_unless(is_string($content->base_render_hash) && is_string($content->base_render_path), RuntimeException::class, 'The base rendering is unavailable.');
                    $key = hash('sha256', json_encode([
                        $content->id, $content->base_render_hash, $width, $height,
                        $content->rotation, $content->dithering, '#FFFFFF', $names, $colors, 'EPD2', $version,
                    ], JSON_THROW_ON_ERROR));
                    $variant = DisplayVariant::query()->find($key);
                    if ($variant !== null && Storage::disk()->exists($variant->path)) {
                        try {
                            $binary = $this->body($variant);
                            $bodyLock = Cache::lock('display-variant-body:'.$variant->body_hash, 3600);
                            $bodyLock->block(30);
                            $bodyLockAcquired = true;
                            $publishedPath = $this->storeBody($variant->body_hash, $binary);
                            if ($variant->path !== $publishedPath) {
                                $oldPath = $variant->path;
                                $variant->path = $publishedPath;
                                self::removeUnreferencedFiles([$oldPath]);
                            }
                            if ($variant->response_id !== $variant->body_hash) {
                                $variant->response_id = $variant->body_hash;
                            }
                            $variant->last_accessed_at = now();
                            $variant->save();

                            return $variant;
                        } catch (RuntimeException $exception) {
                            report($exception);
                            self::remove($variant);
                            $variant = null;
                        }
                    }
                    if ($variant !== null) {
                        $variant->delete();
                    }
                    $png = Storage::disk()->get($content->base_render_path);
                    throw_unless(is_string($png), RuntimeException::class, 'The base rendering could not be read.');
                    $binary = $this->encoder->encode($png, $width, $height, $content->rotation, '#FFFFFF', $colors, $content->dithering === 'ordered', $version);
                    $hash = hash('sha256', $binary);
                    $bodyLock = Cache::lock('display-variant-body:'.$hash, 3600);
                    $bodyLock->block(30);
                    $bodyLockAcquired = true;
                    $publishedPath = $this->storeBody($hash, $binary);

                    return DisplayVariant::query()->create([
                        'id' => $key,
                        'content_id' => $content->id,
                        'response_id' => $hash,
                        'body_hash' => $hash,
                        'path' => $publishedPath,
                        'width' => $width,
                        'height' => $height,
                        'version' => $version,
                        'size' => strlen($binary),
                        'last_accessed_at' => now(),
                    ]);
                });
            } catch (Throwable $exception) {
                if ($publishedPath !== null) {
                    self::removeUnreferencedFiles([$publishedPath]);
                }
                throw $exception;
            } finally {
                if ($bodyLockAcquired) {
                    $bodyLock?->release();
                }
            }
        });
        throw_unless($result instanceof DisplayVariant, RuntimeException::class, 'The display variant could not be generated.');

        return $result;
    }

    public function checkedBase(): bool
    {
        return $this->checkedBase;
    }

    public function body(DisplayVariant $variant): string
    {
        $binary = Storage::disk()->get($variant->path);
        throw_unless(is_string($binary) && strlen($binary) === $variant->size
            && hash_equals($variant->body_hash, hash('sha256', $binary)), RuntimeException::class, 'The cached display variant is missing or corrupt.');

        return $binary;
    }

    private function storeBody(string $hash, string $binary): string
    {
        $path = 'display-variants/'.$hash.'.epd';
        $disk = Storage::disk();
        $existing = $disk->exists($path) ? $disk->get($path) : null;
        if (! is_string($existing) || ! hash_equals($hash, hash('sha256', $existing))) {
            throw_unless($disk->put($path, $binary), RuntimeException::class, 'The display variant could not be stored.');
        }

        return $path;
    }
}
