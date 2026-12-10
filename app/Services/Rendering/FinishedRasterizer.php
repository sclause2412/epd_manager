<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Models\Content;

interface FinishedRasterizer
{
    /**
     * @param  list<array<array-key, mixed>>  $elements
     * @param  array<string, array{name: string, hex: string}>  $palette
     * @param  array<int, array{image: ?string, warning: ?string}>  $images
     * @return array{png: string, pixelIndices: string}
     */
    public function renderWithPixelIndices(Content $content, array $elements, array $palette, array $images): array;
}
