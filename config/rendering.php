<?php

declare(strict_types=1);

return [
    'failure_emails' => (bool) env('RENDER_FAILURE_EMAILS', true),
    'tries' => (int) env('RENDER_TRIES', 3),
    'backoff_seconds' => (int) env('RENDER_BACKOFF_SECONDS', 60),
    'timeout_seconds' => (int) env('RENDER_TIMEOUT_SECONDS', 80),
    'critical_reminder_seconds' => (int) env('RENDER_CRITICAL_REMINDER_SECONDS', 14400),
    'reminder_seconds' => (int) env('RENDER_REMINDER_SECONDS', 86400),
];
