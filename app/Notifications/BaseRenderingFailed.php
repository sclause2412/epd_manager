<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\BaseRenderProblem;
use App\Models\Content;
use App\Models\User;
use App\Support\RenderingQueuePolicy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class BaseRenderingFailed extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public function __construct(
        public readonly string $problemId,
        public readonly string $contentId,
        public readonly string $contentName,
        public readonly string $occurredAt,
        public readonly int $attempts,
        public readonly bool $critical,
        public readonly bool $recovered = false,
        public readonly string $stage = 'base',
    ) {
        $this->onQueue('normal');
        $this->afterCommit();
        $this->tries = RenderingQueuePolicy::tries();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return RenderingQueuePolicy::backoff();
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof User || ! $notifiable->is_active) {
            return false;
        }
        if (! $this->critical && (! config()->boolean('rendering.failure_emails') || ! $notifiable->render_failure_emails)) {
            return false;
        }
        $problem = BaseRenderProblem::query()->find($this->problemId);
        if ($problem === null || ($problem->resolved_at !== null) !== $this->recovered) {
            return false;
        }
        $content = Content::query()->find($this->contentId);
        if ($content === null) {
            return false;
        }

        return $notifiable->permission_admin
            || ($notifiable->permission_edit && $content->users()->whereKey($notifiable->id)->exists());
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $label = $this->stage === 'display' ? 'Display rendering' : 'Base rendering';

        return (new MailMessage)
            ->subject($label.($this->recovered ? ' recovered' : ' failed'))
            ->line($this->recovered ? $label.' has recovered.' : ($this->critical ? 'The '.strtolower($label).' exceeded the 50 MB limit.' : $label.' failed.'))
            ->line('Content: '.$this->contentName)
            ->line('Time: '.$this->occurredAt)
            ->line('Failed attempts: '.$this->attempts)
            ->action('View content', route('contents.show', $this->contentId));
    }
}
