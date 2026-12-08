<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Models\BaseRenderProblem;
use App\Models\Content;
use App\Models\User;
use App\Notifications\BaseRenderingFailed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

final class BaseRenderProblems
{
    public function record(string $contentId, bool $critical, int $attempts): void
    {
        $this->recordProblem($contentId, 'base', null, $critical, $attempts);
    }

    public function recordVariant(string $contentId, string $variantKey, bool $critical, int $attempts): void
    {
        $this->recordProblem($contentId, 'display', $variantKey, $critical, $attempts);
    }

    public function resolve(string $contentId): void
    {
        $this->resolveProblem($contentId, 'base', null);
    }

    public function resolveVariant(string $contentId, string $variantKey): void
    {
        $this->resolveProblem($contentId, 'display', $variantKey);
    }

    public function markDelivered(string $problemId, string $userId): void
    {
        DB::transaction(function () use ($problemId, $userId): void {
            $problem = BaseRenderProblem::query()->lockForUpdate()->find($problemId);
            if ($problem === null) {
                return;
            }
            if (! in_array($userId, $problem->recipients, true)) {
                $problem->recipients = [...$problem->recipients, $userId];
                $problem->save();
            }
            if ($problem->resolved_at !== null && $problem->content_id !== null) {
                $this->notify($problem, true, [$userId]);
            }
        });
    }

    public function repeatDue(): void
    {
        BaseRenderProblem::query()->whereNull('resolved_at')->whereNotNull('content_id')
            ->orderBy('id')->chunkById(100, function (Collection $problems): void {
                foreach ($problems as $problem) {
                    DB::transaction(function () use ($problem): void {
                        $problem = BaseRenderProblem::query()->lockForUpdate()->find($problem->id);
                        if ($problem === null || $problem->resolved_at !== null || $problem->content_id === null) {
                            return;
                        }
                        $interval = config()->integer($problem->critical ? 'rendering.critical_reminder_seconds' : 'rendering.reminder_seconds');
                        if ($problem->last_notified_at === null || $problem->last_notified_at->lte(now()->subSeconds($interval))) {
                            $this->notify($problem);
                        }
                    });
                }
            });
    }

    private function recordProblem(string $contentId, string $stage, ?string $variantKey, bool $critical, int $attempts): void
    {
        DB::transaction(function () use ($contentId, $stage, $variantKey, $critical, $attempts): void {
            $content = Content::query()->lockForUpdate()->find($contentId);
            if ($content === null) {
                return;
            }
            $problem = BaseRenderProblem::query()->where('content_id', $contentId)->where('stage', $stage)
                ->where('variant_key', $variantKey)->whereNull('resolved_at')->first();
            if ($problem === null) {
                $problem = BaseRenderProblem::query()->create([
                    'content_id' => $contentId,
                    'content_name' => $content->name,
                    'stage' => $stage,
                    'variant_key' => $variantKey,
                    'critical' => $critical,
                    'attempts' => $attempts,
                    'recipients' => [],
                ]);
                $this->notify($problem);

                return;
            }
            $wasCritical = $problem->critical;
            $problem->critical = $problem->critical || $critical;
            $problem->attempts = max($problem->attempts, $attempts);
            $problem->save();
            if ($critical && ! $wasCritical) {
                $this->notify($problem);
            }
        });
    }

    private function resolveProblem(string $contentId, string $stage, ?string $variantKey): void
    {
        DB::transaction(function () use ($contentId, $stage, $variantKey): void {
            $content = Content::query()->lockForUpdate()->find($contentId);
            if ($content === null) {
                return;
            }
            $problems = BaseRenderProblem::query()->where('content_id', $contentId)->where('stage', $stage)
                ->where('variant_key', $variantKey)->whereNull('resolved_at')->lockForUpdate()->get();
            foreach ($problems as $problem) {
                $problem->resolved_at = now();
                $problem->save();
                $this->notify($problem, true);
            }
        });
    }

    /** @param list<string>|null $recipientIds */
    private function notify(BaseRenderProblem $problem, bool $recovered = false, ?array $recipientIds = null): void
    {
        throw_unless(is_string($problem->content_id), RuntimeException::class, 'The rendering problem no longer has a content.');
        if (! $problem->critical && ! config()->boolean('rendering.failure_emails')) {
            return;
        }
        $recipients = User::query()->where('is_active', true)
            ->where(function (Builder $query) use ($problem): void {
                $query->where('permission_admin', true)
                    ->orWhere(function (Builder $query) use ($problem): void {
                        $query->where('permission_edit', true)
                            ->whereHas('contents', fn (Builder $query) => $query->whereKey($problem->content_id));
                    });
            });
        if (! $problem->critical) {
            $recipients->where('render_failure_emails', true);
        }
        if ($recovered) {
            $recipients->whereKey($recipientIds ?? $problem->recipients);
        }
        $users = $recipients->get();
        if ($users->isEmpty()) {
            return;
        }
        Notification::send($users, new BaseRenderingFailed(
            $problem->id,
            $problem->content_id,
            $problem->content_name,
            now(config()->string('app.timezone'))->format('Y-m-d H:i:s T'),
            $problem->attempts,
            $problem->critical,
            $recovered,
            $problem->stage,
        ));
        if (! $recovered) {
            $problem->last_notified_at = now();
            $problem->save();
        }
    }
}
