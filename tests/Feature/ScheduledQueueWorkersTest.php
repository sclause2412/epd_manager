<?php

declare(strict_types=1);

use App\Jobs\RenderBaseContent;
use App\Jobs\RepeatBaseRenderNotifications;
use App\Jobs\ScheduleFinishedRenders;
use App\Models\Content;
use Illuminate\Console\Scheduling\Schedule as Scheduler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Sleep;

test('scheduled rendering queues only due active contents without an existing request', function (): void {
    $this->freezeTime();
    Queue::fake([RenderBaseContent::class]);
    $neverRendered = Content::factory()->create(['rendering_mode' => 'scheduled', 'schedule_interval' => 60]);
    $due = Content::factory()->create(['rendering_mode' => 'scheduled', 'schedule_interval' => 60]);
    $due->forceFill(['finished_render_checked_at' => now()->subMinutes(60)])->save();
    $notDue = Content::factory()->create(['rendering_mode' => 'scheduled', 'schedule_interval' => 60]);
    $notDue->forceFill(['finished_render_checked_at' => now()->subMinutes(59)])->save();
    $queued = Content::factory()->create(['rendering_mode' => 'scheduled', 'schedule_interval' => 60]);
    $queued->forceFill(['finished_render_status' => 'queued', 'finished_render_request_id' => 'existing'])->save();
    $running = Content::factory()->create(['rendering_mode' => 'scheduled', 'schedule_interval' => 60]);
    $running->forceFill(['finished_render_status' => 'running', 'finished_render_request_id' => 'running'])->save();
    $inactive = Content::factory()->create(['rendering_mode' => 'scheduled', 'schedule_interval' => 60, 'active' => false]);
    $live = Content::factory()->create(['rendering_mode' => 'live']);
    $withoutInterval = Content::factory()->create(['rendering_mode' => 'scheduled', 'schedule_interval' => null]);

    (new ScheduleFinishedRenders)->handle();

    foreach ([$neverRendered, $due] as $content) {
        $content->refresh();
        expect($content->finished_render_status)->toBe('queued')
            ->and($content->finished_render_request_id)->not->toBeNull();
        Queue::assertPushed(RenderBaseContent::class, fn (RenderBaseContent $job): bool => $job->contentId === $content->id
            && $job->requestId === $content->finished_render_request_id && $job->queue === 'normal');
    }
    Queue::assertPushed(RenderBaseContent::class, 2);
    expect($notDue->refresh()->finished_render_status)->toBeNull()
        ->and($queued->refresh()->finished_render_request_id)->toBe('existing')
        ->and($running->refresh()->finished_render_request_id)->toBe('running')
        ->and($inactive->refresh()->finished_render_status)->toBeNull()
        ->and($live->refresh()->finished_render_status)->toBeNull()
        ->and($withoutInterval->refresh()->finished_render_status)->toBeNull();
});

test('scheduled rendering rechecks whether another request was queued after selection', function (): void {
    Queue::fake([RenderBaseContent::class]);
    $content = Content::factory()->create(['rendering_mode' => 'scheduled', 'schedule_interval' => 60]);
    Content::retrieved(function (Content $candidate) use ($content): void {
        if ($candidate->id === $content->id) {
            DB::table('contents')->where('id', $content->id)->update([
                'finished_render_status' => 'queued',
                'finished_render_request_id' => 'other-request',
            ]);
        }
    });

    (new ScheduleFinishedRenders)->handle();

    Queue::assertNotPushed(RenderBaseContent::class);
    expect($content->refresh()->finished_render_request_id)->toBe('other-request');
});

test('scheduled workers use the configured priorities and independent overlap locks', function (): void {
    config([
        'queue.scheduled_workers.high' => 2,
        'queue.scheduled_workers.normal' => 1,
        'queue.scheduled_workers.low' => 0,
        'rendering.timeout_seconds' => 75,
        'rendering.tries' => 3,
    ]);
    $schedule = new Scheduler;
    Schedule::swap($schedule);

    require base_path('routes/console.php');

    $workers = collect($schedule->events())->filter(fn ($event): bool => str_contains($event->command ?? '', 'queue:work'))->values();
    expect($workers)->toHaveCount(3);
    expect($workers->pluck('command')->implode("\n"))
        ->toContain("--queue='high'", "--queue='normal'", "--name='scheduled-high-1'", "--name='scheduled-high-2'", '--stop-when-empty', '--max-time=60', '--timeout=75', '--tries=3')
        ->not->toContain("--queue='low'");
    expect($workers->pluck('expression')->unique()->all())->toBe(['* * * * *']);
    expect($workers->map(fn ($worker): string => $worker->mutexName())->unique())->toHaveCount(3);

    foreach ($workers as $worker) {
        expect($worker->onOneServer)->toBeTrue()
            ->and($worker->runInBackground)->toBeTrue()
            ->and($worker->withoutOverlapping)->toBeTrue()
            ->and($worker->shouldSkipDueToOverlapping())->toBeFalse()
            ->and($worker->shouldSkipDueToOverlapping())->toBeTrue();
        $worker->mutex->forget($worker);
    }
});

test('negative scheduled worker counts are rejected', function (): void {
    config(['queue.scheduled_workers.high' => -1]);
    Schedule::swap(new Scheduler);

    expect(fn () => require base_path('routes/console.php'))
        ->toThrow(RuntimeException::class, 'Scheduled high queue worker count must not be negative.');
});

test('the scheduler starts a worker that processes queued jobs and exits', function (): void {
    $database = tempnam(sys_get_temp_dir(), 'epd-scheduled-queue-');
    expect($database)->not->toBeFalse();
    $environment = [
        'APP_ENV' => 'testing',
        'APP_CONFIG_CACHE' => $database.'.config.php',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $database,
        'DB_URL' => '',
        'DB_QUEUE_CONNECTION' => 'sqlite',
        'DB_QUEUE_TABLE' => 'jobs',
        'DB_CACHE_CONNECTION' => 'sqlite',
        'DB_CACHE_LOCK_CONNECTION' => 'sqlite',
        'DB_CACHE_TABLE' => 'cache',
        'DB_CACHE_LOCK_TABLE' => 'cache_locks',
        'CACHE_STORE' => 'database',
        'QUEUE_CONNECTION' => 'database',
        'QUEUE_SCHEDULE_WORKERS_HIGH' => '0',
        'QUEUE_SCHEDULE_WORKERS_NORMAL' => '0',
        'QUEUE_SCHEDULE_WORKERS_LOW' => '1',
        'RENDER_TIMEOUT_SECONDS' => '80',
        'RENDER_TRIES' => '3',
    ];
    config([
        'database.connections.scheduled_worker_test' => [
            'driver' => 'sqlite',
            'database' => $database,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],
        'queue.connections.scheduled_worker_test' => [
            'driver' => 'database',
            'connection' => 'scheduled_worker_test',
            'table' => 'jobs',
            'queue' => 'low',
            'retry_after' => 90,
        ],
        'queue.scheduled_workers' => ['high' => 0, 'normal' => 0, 'low' => 1],
        'rendering.timeout_seconds' => 80,
        'rendering.tries' => 3,
    ]);
    $schedule = new Scheduler;
    Schedule::swap($schedule);
    require base_path('routes/console.php');
    $workerMutex = collect($schedule->events())
        ->first(fn ($event): bool => str_contains($event->command ?? '', 'queue:work'))
        ->mutexName();

    try {
        $migration = Process::path(base_path())->env($environment)
            ->run([PHP_BINARY, 'artisan', 'migrate', '--force', '--no-interaction']);
        expect($migration->successful())->toBeTrue($migration->errorOutput());

        Queue::connection('scheduled_worker_test')->pushOn('low', new RepeatBaseRenderNotifications);
        expect(DB::connection('scheduled_worker_test')->table('jobs')->count())->toBe(1);

        $run = Process::path(base_path())->env($environment)
            ->run([PHP_BINARY, 'artisan', 'schedule:run', '--no-interaction']);
        expect($run->successful())->toBeTrue($run->errorOutput());

        $deadline = microtime(true) + 10;
        do {
            $remainingJobs = DB::connection('scheduled_worker_test')->table('jobs')->count();
            $workerLocks = DB::connection('scheduled_worker_test')->table('cache_locks')
                ->where('key', 'like', '%'.$workerMutex)->count();
            if ($remainingJobs === 0 && $workerLocks === 0) {
                break;
            }
            Sleep::usleep(100_000);
        } while (microtime(true) < $deadline);

        expect($remainingJobs)->toBe(0)
            ->and($workerLocks)->toBe(0);
    } finally {
        DB::purge('scheduled_worker_test');
        throw_unless(File::delete($database), RuntimeException::class, 'Unable to remove the temporary scheduler test database.');
    }
});
