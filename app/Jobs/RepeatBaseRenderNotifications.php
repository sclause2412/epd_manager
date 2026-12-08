<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Rendering\BaseRenderProblems;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RepeatBaseRenderNotifications implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(BaseRenderProblems $problems): void
    {
        $problems->repeatDue();
    }
}
