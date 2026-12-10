<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Content;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ScheduleFinishedRenders implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(): void
    {
        Content::query()->where('active', true)->where('rendering_mode', 'scheduled')
            ->whereNotNull('schedule_interval')->orderBy('id')
            ->chunkById(100, function (Collection $contents): void {
                foreach ($contents as $candidate) {
                    DB::transaction(function () use ($candidate): void {
                        $content = Content::query()->lockForUpdate()->find($candidate->id);
                        if ($content === null || ! $content->active || $content->rendering_mode !== 'scheduled'
                            || $content->schedule_interval === null
                            || in_array($content->finished_render_status, ['queued', 'running'], true)) {
                            return;
                        }
                        $checkedAt = $content->finished_render_checked_at ?? $content->finished_rendered_at;
                        if ($checkedAt !== null && $checkedAt->copy()->addMinutes($content->schedule_interval)->isFuture()) {
                            return;
                        }
                        $content->finished_render_request_id = (string) Str::uuid();
                        $content->finished_render_status = 'queued';
                        $content->finished_render_warnings = null;
                        $content->save();
                        dispatch(new RenderBaseContent($content->id, $content->finished_render_request_id));
                    });
                }
            });
    }
}
