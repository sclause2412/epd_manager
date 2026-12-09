<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** @phpstan-import-type DisplayLayer from DisplayBarcodeComposer */
final class PreviewImageStore
{
    /** @param list<DisplayLayer> $layers */
    public function put(string $contentId, string $userId, string $png, array $layers = []): string
    {
        $token = bin2hex(random_bytes(32));
        $stored = Cache::put($this->cacheKey($token), [
            'content_id' => $contentId,
            'user_id' => $userId,
            'png' => base64_encode($png),
            'layers' => json_encode($layers, JSON_THROW_ON_ERROR),
        ], now()->addMinutes(10));

        throw_unless($stored, RuntimeException::class, 'Could not cache the rendered content preview.');

        return $token;
    }

    public function get(string $contentId, string $userId, string $token): ?string
    {
        return $this->cachedPreview($contentId, $userId, $token)['png'] ?? null;
    }

    /** @return array{png: string, layers: list<DisplayLayer>}|null */
    public function snapshot(string $contentId, string $userId, string $token): ?array
    {
        $preview = $this->cachedPreview($contentId, $userId, $token);
        if ($preview === null || $preview['layers'] === null) {
            return null;
        }

        return ['png' => $preview['png'], 'layers' => DisplayBarcodeComposer::decodeLayers($preview['layers'])];
    }

    /** @return array{png: string, layers: ?string}|null */
    private function cachedPreview(string $contentId, string $userId, string $token): ?array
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

        if (! is_string($png) || ! str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
            return null;
        }

        return ['png' => $png, 'layers' => is_string($preview['layers'] ?? null) ? $preview['layers'] : null];
    }

    private function cacheKey(string $token): string
    {
        return 'content-rendered-preview.'.$token;
    }
}
