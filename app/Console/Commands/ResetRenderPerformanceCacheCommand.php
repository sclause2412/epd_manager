<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DisplayVariant;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

#[Signature('performance:reset-render-cache {--force : Skip the confirmation}')]
#[Description('Reset content render data for cold-start performance tests')]
final class ResetRenderPerformanceCacheCommand extends Command
{
    public function handle(): int
    {
        $store = Cache::getStore();
        if (! $store instanceof DatabaseStore) {
            $this->error('The reset requires a database cache store to remove content entries without clearing unrelated cache data.');

            return self::FAILURE;
        }
        $storeName = config()->string('cache.default');
        $table = config()->string("cache.stores.{$storeName}.table");
        $prefix = $store->getPrefix();
        $keys = [];
        foreach ($store->getConnection()->table($table)->pluck('key') as $key) {
            throw_unless(is_string($key), RuntimeException::class, 'The database cache contains an invalid key.');
            if (str_starts_with($key, $prefix.'finished-preview:')
                || str_starts_with($key, $prefix.'content-rendered-preview.')
                || str_starts_with($key, $prefix.'external-image:')
                || str_starts_with($key, $prefix.'epd2.response.')) {
                $keys[] = substr($key, strlen($prefix));
            }
        }

        $this->warn('Stop queue workers, the scheduler, and display requests before resetting. Issued display responses will stop working.');
        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->error('Use --force to reset without an interactive confirmation.');

                return self::FAILURE;
            }
            if (! $this->confirm('Remove all finished renders, display variants, and related content cache entries?', true)) {
                $this->info('Reset cancelled.');

                return self::SUCCESS;
            }
        }

        DB::transaction(function (): void {
            DisplayVariant::query()->delete();
            DB::table('contents')->update([
                'finished_render_path' => null,
                'finished_render_hash' => null,
                'finished_render_input_hash' => null,
                'finished_rendered_at' => null,
                'finished_render_checked_at' => null,
                'finished_render_status' => null,
                'finished_render_request_id' => null,
                'finished_render_warnings' => null,
                'finished_render_snapshot' => null,
            ]);
        });

        foreach (['finished-renders', 'display-variants', 'base-renders', 'epd2'] as $directory) {
            $disk = Storage::disk();
            if ($disk->directoryExists($directory)) {
                throw_unless($disk->deleteDirectory($directory), RuntimeException::class, "The {$directory} directory could not be removed.");
            }
        }
        foreach ($keys as $key) {
            throw_unless(Cache::forget($key), RuntimeException::class, 'A content cache entry could not be removed.');
        }

        $this->info('Render data reset. Uploaded images and overview previews were retained.');

        return self::SUCCESS;
    }
}
