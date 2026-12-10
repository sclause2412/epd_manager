<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\BaseRenderSizeExceeded;
use App\Models\Content;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\BaseRenderProblems;
use App\Support\RenderingQueuePolicy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class RenderBaseContent implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    public function __construct(public readonly string $contentId, public readonly string $requestId)
    {
        $this->onQueue('normal');
        $this->afterCommit();
        $this->timeout = config()->integer('rendering.timeout_seconds');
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

    public function handle(BaseContentRenderer $renderer, BaseRenderProblems $problems): void
    {
        $content = Content::query()->find($this->contentId);
        if ($content === null) {
            return;
        }
        $this->setStatus('running');
        try {
            $renderer->render($content);
        } catch (BaseRenderSizeExceeded $exception) {
            DB::transaction(function () use ($problems): void {
                $content = Content::query()->lockForUpdate()->find($this->contentId);
                if ($content !== null && $content->finished_render_request_id === $this->requestId) {
                    $problems->record($this->contentId, true, $this->attempts());
                }
            });
            throw $exception;
        }

        DB::transaction(function () use ($renderer, $problems): void {
            $content = Content::query()->lockForUpdate()->find($this->contentId);
            if ($content === null || $content->finished_render_request_id !== $this->requestId) {
                return;
            }
            $problems->resolve($this->contentId);
            $this->setStatus('completed', $renderer->warnings());
        });
    }

    public function failed(?Throwable $exception): void
    {
        DB::transaction(function () use ($exception): void {
            $content = Content::query()->lockForUpdate()->find($this->contentId);
            if ($content !== null && $this->setStatus('failed')) {
                resolve(BaseRenderProblems::class)->record($this->contentId, $exception instanceof BaseRenderSizeExceeded, $this->attempts());
            }
        });
    }

    /** @param list<string>|null $warnings */
    private function setStatus(string $status, ?array $warnings = null): bool
    {
        return Content::query()->whereKey($this->contentId)->where('finished_render_request_id', $this->requestId)->update([
            'finished_render_status' => $status,
            'finished_render_warnings' => $warnings === null ? null : json_encode($warnings, JSON_THROW_ON_ERROR),
        ]) > 0;
    }
}
