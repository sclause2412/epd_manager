<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class PreviewImageStore
{
    public function put(string $contentId, string $userId, string $png): string
    {
        $token = bin2hex(random_bytes(32));
        $stored = Cache::put($this->cacheKey($token), [
            'content_id' => $contentId,
            'user_id' => $userId,
            'png' => base64_encode($png),
        ], now()->addMinutes(10));

        throw_unless($stored, RuntimeException::class, 'Could not cache the rendered content preview.');

        return $token;
    }

    public function get(string $contentId, string $userId, string $token): ?string
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        $preview = Cache::get($this->cacheKey($token));
        if (
            ! is_array($preview)
            || ($preview['content_id'] ?? null) !== $contentId
            || ($preview['user_id'] ?? null) !== $userId
            || ! is_string($preview['png'] ?? null)
        ) {
            return null;
        }

        $png = base64_decode($preview['png'], true);

        return is_string($png) && str_starts_with($png, "\x89PNG\r\n\x1a\n")
            ? $png
            : null;
    }

    private function cacheKey(string $token): string
    {
        return 'content-rendered-preview.'.$token;
    }
}
