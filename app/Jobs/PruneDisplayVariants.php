<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Content;
use App\Models\DisplayVariant;
use App\Services\Display\DisplayVariantCache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PruneDisplayVariants implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(): void
    {
        $cutoff = now()->subDays(10);
        DisplayVariant::query()->where('last_accessed_at', '<=', $cutoff)->orderBy('id')
            ->chunkById(100, function (Collection $variants) use ($cutoff): void {
                foreach ($variants as $variant) {
                    DB::transaction(function () use ($variant, $cutoff): void {
                        $content = Content::query()->lockForUpdate()->find($variant->content_id);
                        if ($content === null) {
                            return;
                        }
                        $current = DisplayVariant::query()->whereKey($variant->id)->lockForUpdate()->first();
                        if ($current !== null && $current->last_accessed_at->lte($cutoff)) {
                            DisplayVariantCache::remove($current);
                        }
                    });
                }
            });
    }
}
