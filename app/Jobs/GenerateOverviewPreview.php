<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Content;
use App\Models\LogicalColor;
use App\Services\Rendering\BaseContentRenderer;
use App\Support\ContentPalette;
use App\Support\RenderingQueuePolicy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class GenerateOverviewPreview implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    public function __construct(public readonly string $contentId, public readonly string $layoutHash)
    {
        $this->onQueue('normal');
        $this->afterCommit();
        $this->timeout = config()->integer('rendering.timeout_seconds');
    }

    public static function layoutHash(Content $content): string
    {
        return hash('sha256', json_encode([
            $content->layout, $content->base_width, $content->base_height, $content->language,
        ], JSON_THROW_ON_ERROR));
    }

    public function tries(): int
    {
        return RenderingQueuePolicy::tries();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return RenderingQueuePolicy::backoff();
    }

    public function handle(BaseContentRenderer $renderer): void
    {
        Cache::lock('overview-preview:'.$this->contentId, 3600)->block(30, function () use ($renderer): void {
            $content = Content::query()->find($this->contentId);
            if ($content === null || ! hash_equals($this->layoutHash, self::layoutHash($content))) {
                return;
            }

            $palette = ContentPalette::forContent($content->id);
            $png = $renderer->previewSnapshot($content)->png;
            $source = imagecreatefromstring($png);
            throw_unless($source !== false, RuntimeException::class, 'The overview preview could not be decoded.');
            $width = imagesx($source);
            $height = imagesy($source);
            $scale = min(1, 100 / $width, 100 / $height);
            $targetWidth = max(1, (int) round($width * $scale));
            $targetHeight = max(1, (int) round($height * $scale));
            $thumbnail = imagecreatetruecolor($targetWidth, $targetHeight);
            throw_unless($thumbnail !== false && imagecopyresampled($thumbnail, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height), RuntimeException::class, 'The overview preview could not be resized.');
            ob_start();
            $encoded = imagepng($thumbnail);
            $bytes = ob_get_clean();
            throw_unless($encoded && is_string($bytes), RuntimeException::class, 'The overview preview could not be encoded.');

            DB::transaction(function () use ($content, $palette, $bytes): void {
                LogicalColor::query()->whereIn('id', array_keys($palette))->orderBy('id')->lockForUpdate()->get();
                $current = Content::query()->lockForUpdate()->find($content->id);
                if ($current === null || ! hash_equals($this->layoutHash, self::layoutHash($current))
                    || ContentPalette::forContent($current->id) !== $palette) {
                    return;
                }
                throw_unless(Storage::disk()->put($current->overviewPreviewPath(), $bytes), RuntimeException::class, 'The overview preview could not be stored.');
            });
        });
    }
}
