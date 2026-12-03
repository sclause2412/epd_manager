<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

final class RenderingQueuePolicy
{
    public static function tries(): int
    {
        $tries = config()->integer('rendering.tries');
        throw_if($tries < 1, RuntimeException::class, 'Rendering attempts must be at least one.');

        return $tries;
    }

    /** @return list<int> */
    public static function backoff(): array
    {
        $delay = config()->integer('rendering.backoff_seconds');
        throw_if($delay < 1, RuntimeException::class, 'Rendering retry delay must be positive.');
        $delays = [];
        for ($attempt = 1; $attempt < self::tries(); $attempt++) {
            $delays[] = $delay;
            if ($attempt < self::tries() - 1) {
                throw_if($delay > intdiv(PHP_INT_MAX, 2), RuntimeException::class, 'Rendering retry delay is too large.');
                $delay *= 2;
            }
        }

        return $delays;
    }
}
