<?php

declare(strict_types=1);

use App\Jobs\PruneDisplayVariants;
use App\Jobs\RepeatBaseRenderNotifications;
use App\Jobs\ScheduleFinishedRenders;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new RepeatBaseRenderNotifications)->everyMinute()->onOneServer();
Schedule::job(new PruneDisplayVariants)->daily()->onOneServer();
Schedule::job(new ScheduleFinishedRenders)->everyMinute()->onOneServer();

foreach (['high', 'normal', 'low'] as $priority) {
    $workerCount = config()->integer("queue.scheduled_workers.{$priority}");
    throw_if($workerCount < 0, RuntimeException::class, "Scheduled {$priority} queue worker count must not be negative.");

    for ($worker = 1; $worker <= $workerCount; $worker++) {
        Schedule::command('queue:work', [
            '--queue' => $priority,
            '--name' => "scheduled-{$priority}-{$worker}",
            '--stop-when-empty',
            '--max-time' => 60,
            '--timeout' => config()->integer('rendering.timeout_seconds'),
            '--tries' => config()->integer('rendering.tries'),
        ])
            ->everyMinute()
            ->createMutexNameUsing("framework/schedule-queue-worker-{$priority}-{$worker}")
            ->onOneServer()
            ->withoutOverlapping()
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/scheduled-queue-workers.log'))
            ->onFailure(fn () => Log::error('Scheduled queue worker failed.', [
                'queue' => $priority,
                'worker' => $worker,
            ]));
    }
}
