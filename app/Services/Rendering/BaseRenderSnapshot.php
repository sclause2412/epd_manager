<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Models\Content;

final readonly class BaseRenderSnapshot
{
    /** @param array<string, array{name: string, hex: string}> $palette */
    public function __construct(
        public Content $content,
        public string $png,
        public array $palette,
        public string $hash,
        public bool $missingImages = false,
    ) {}
}
