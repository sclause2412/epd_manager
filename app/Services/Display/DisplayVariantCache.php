<?php

declare(strict_types=1);

namespace App\Services\Display;

use App\Exceptions\BaseRenderSizeExceeded;
use App\Exceptions\DisplayDimensionsIncompatible;
use App\Exceptions\DisplayRenderSizeExceeded;
use App\Exceptions\FinishedRenderFailed;
use App\Exceptions\FinishedRenderUnavailable;
use App\Jobs\RenderDisplayVariant;
use App\Models\Content;
use App\Models\DisplayVariant;
use App\Services\Epd2\DisplayRasterEncoder;
use App\Services\Epd2\Epd2Encoder;
use App\Services\Epd2\ImageProcessor;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\BaseRenderProblems;
use App\Services\Rendering\BaseRenderSnapshot;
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
    public const CODE_COMPOSITION_VERSION = 'element-dithering-v1';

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
                $hash = pathinfo($path, PATHINFO_FILENAME);
                Cache::lock('display-variant-body:'.$hash, 3600)->block(30, function () use ($path): void {
                    if (! DisplayVariant::query()->where('path', $path)->exists()) {
                        report_unless(Storage::disk()->delete($path), new RuntimeException('An unreferenced display variant could not be removed.'));
                    }
                });
            }
        });
    }

    /**
     * @param  list<string>  $names
     * @param  list<string|null>  $colors
     */
    public function generate(Content $content, int $width, int $height, array $names, array $colors, int $version = 1, bool $allowFallback = true): DisplayVariant
    {
        throw_unless(in_array($version, [1, 2], true), RuntimeException::class, 'Invalid EPD2 format version.');
        $this->checkedBase = false;
        $size = ImageProcessor::totalSize($width, $height, count($colors));
        if ($version === 1 && $size > Epd2Encoder::MAX_BYTES) {
            Log::error('Display rendering exceeds the size limit.', ['content_id' => $content->id, 'stage' => 'display', 'bytes' => $size]);
            throw new DisplayRenderSizeExceeded('The display rendering exceeds the 50 MB limit.');
        }
        $requestKey = self::requestKey($content->id, $width, $height, $names, $colors, $version);

        $result = Cache::lock('display-variant:'.$requestKey, 3600)->block(30, function () use ($content, $width, $height, $names, $colors, $version, $allowFallback): DisplayVariant {
            $content = Content::query()->findOrFail($content->id);
            throw_unless($content->active, RuntimeException::class, 'The content is inactive.');
            throw_unless(in_array($content->rendering_mode, ['live', 'scheduled'], true), RuntimeException::class, 'The content rendering mode is invalid.');
            $checkedAt = $content->finished_render_checked_at ?? $content->finished_rendered_at;
            $due = $content->rendering_mode === 'live'
                || ($checkedAt !== null && $content->schedule_interval !== null
                    && $checkedAt->copy()->addMinutes($content->schedule_interval)->isPast());
            $snapshot = $due ? null : $this->baseRenderer->lastSuccessful($content);
            $due = $due || $snapshot === null;
            if ($due) {
                try {
                    $snapshot = $this->baseRenderer->displaySnapshot($content);
                    $this->checkedBase = true;
                } catch (Throwable $exception) {
                    throw_unless($allowFallback, fn () => new FinishedRenderFailed('The finished content rendering failed.', previous: $exception));
                    report($exception);
                    if ($exception instanceof BaseRenderSizeExceeded) {
                        resolve(BaseRenderProblems::class)->record($content->id, true, 1);
                    }
                    dispatch(new RenderDisplayVariant($content->id, $width, $height, $names, $colors, $version));
                    $snapshot = $this->baseRenderer->lastSuccessful(Content::query()->findOrFail($content->id));
                    throw_if($snapshot === null || ! $this->compatible($snapshot, $width, $height, $names), fn () => new FinishedRenderUnavailable('No compatible finished rendering is available.', previous: $exception));
                }
            }
            throw_unless($this->compatible($snapshot, $width, $height, $names), DisplayDimensionsIncompatible::class, 'The display is incompatible with the finished content.');
            $publishedPath = null;
            /** @var Lock|null $bodyLock */
            $bodyLock = null;
            $bodyLockAcquired = false;
            try {
                $prepared = DB::transaction(function () use ($content, $snapshot, $width, $height, $names, $version): array {
                    $current = Content::query()->lockForUpdate()->findOrFail($content->id);
                    throw_unless($current->active && $current->activation_generation === $content->activation_generation, RuntimeException::class, 'The content status changed during rendering.');
                    $key = hash('sha256', json_encode([
                        $content->id, $snapshot->hash, $width, $height,
                        $snapshot->content->rotation, $names, 'EPD2', $version,
                    ], JSON_THROW_ON_ERROR));
                    $variant = DisplayVariant::query()->find($key);
                    if ($variant !== null && Storage::disk()->exists($variant->path)) {
                        try {
                            $binary = $this->body($variant);
                        } catch (RuntimeException $exception) {
                            report($exception);
                            self::remove($variant);
                            $variant = null;
                        }
                        if ($variant !== null) {
                            if ($variant->content_id === $content->id
                                && $variant->path === 'display-variants/'.$variant->body_hash.'.epd') {
                                $variant->fill([
                                    'response_id' => $variant->body_hash,
                                    'width' => $width,
                                    'height' => $height,
                                    'version' => $version,
                                    'last_accessed_at' => now(),
                                ])->save();

                                return ['variant' => $variant];
                            }

                            return ['content' => $content, 'key' => $key, 'binary' => $binary, 'old_path' => $variant->path];
                        }
                    }
                    if ($variant !== null) {
                        $variant->delete();
                    }

                    return ['content' => $content, 'key' => $key];
                });
                if (isset($prepared['variant'])) {
                    return $prepared['variant'];
                }
                $content = $prepared['content'];
                $binary = $prepared['binary'] ?? $this->encoder->encodeIndexed(
                    $snapshot->png, $snapshot->palette, $names, $snapshot->content->rotation, $version,
                );
                $hash = hash('sha256', $binary);
                $bodyLock = Cache::lock('display-variant-body:'.$hash, 3600);
                $bodyLock->block(30);
                $bodyLockAcquired = true;
                $publishedPath = $this->storeBody($hash, $binary);

                return DB::transaction(function () use ($content, $prepared, $hash, $binary, $publishedPath, $width, $height, $version): DisplayVariant {
                    $current = Content::query()->lockForUpdate()->findOrFail($content->id);
                    throw_unless($current->active && $current->activation_generation === $content->activation_generation, RuntimeException::class, 'The content status changed during rendering.');

                    $variant = DisplayVariant::query()->updateOrCreate(['id' => $prepared['key']], [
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
                    if (isset($prepared['old_path']) && $prepared['old_path'] !== $publishedPath) {
                        self::removeUnreferencedFiles([$prepared['old_path']]);
                    }

                    return $variant;
                });
            } catch (Throwable $exception) {
                if ($bodyLockAcquired) {
                    $bodyLock?->release();
                    $bodyLockAcquired = false;
                }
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

    /** @param list<string> $names */
    private function compatible(BaseRenderSnapshot $snapshot, int $width, int $height, array $names): bool
    {
        [$orientedWidth, $orientedHeight] = ContentDimensionValidator::contentOrientedDisplayDimensions($width, $height, $snapshot->content->rotation);
        if ($orientedWidth !== $snapshot->content->base_width || $orientedHeight !== $snapshot->content->base_height) {
            return false;
        }
        foreach (array_slice(array_values($snapshot->palette), 1) as $color) {
            if (! in_array(strtolower(trim($color['name'])), $names, true)) {
                return false;
            }
        }

        return true;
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
