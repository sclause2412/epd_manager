<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\BaseRenderSizeExceeded;
use App\Exceptions\DisplayDimensionsIncompatible;
use App\Exceptions\DisplayRenderSizeExceeded;
use App\Exceptions\FinishedRenderFailed;
use App\Models\Content;
use App\Services\Display\DisplayVariantCache;
use App\Services\Rendering\BaseRenderProblems;
use App\Support\RenderingQueuePolicy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RenderDisplayVariant implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    public int $version = 1;

    /**
     * @param  list<string>  $names
     * @param  list<string|null>  $colors
     */
    public function __construct(
        public readonly string $contentId,
        public readonly int $width,
        public readonly int $height,
        public readonly array $names,
        public readonly array $colors,
        int $version = 1,
    ) {
        $this->version = $version;
        $this->onQueue('high');
        $this->afterCommit();
        $this->timeout = config()->integer('rendering.timeout_seconds');
    }

    public function uniqueId(): string
    {
        return DisplayVariantCache::requestKey($this->contentId, $this->width, $this->height, $this->names, $this->colors, $this->version);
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

    public function handle(DisplayVariantCache $cache, BaseRenderProblems $problems): void
    {
        $content = Content::query()->find($this->contentId);
        if ($content === null || ! $content->active) {
            return;
        }
        try {
            $cache->generate($content, $this->width, $this->height, $this->names, $this->colors, $this->version, allowFallback: false);
        } catch (DisplayDimensionsIncompatible $exception) {
            Log::info('Display rendering retry no longer matches content dimensions.', ['content_id' => $this->contentId]);

            return;
        } catch (FinishedRenderFailed $exception) {
            if ($exception->getPrevious() instanceof BaseRenderSizeExceeded) {
                $problems->record($this->contentId, true, $this->attempts());
            }
            throw $exception;
        } catch (DisplayRenderSizeExceeded $exception) {
            $problems->recordVariant($this->contentId, $this->uniqueId(), true, $this->attempts());
            throw $exception;
        }
        if ($cache->checkedBase()) {
            $problems->resolve($this->contentId);
        }
        $problems->resolveVariant($this->contentId, $this->uniqueId());
    }

    public function failed(?Throwable $exception): void
    {
        $problems = resolve(BaseRenderProblems::class);
        if ($exception instanceof FinishedRenderFailed) {
            $problems->record($this->contentId, $exception->getPrevious() instanceof BaseRenderSizeExceeded, $this->attempts());

            return;
        }
        $problems->recordVariant($this->contentId, $this->uniqueId(), $exception instanceof DisplayRenderSizeExceeded, $this->attempts());
    }
}
