<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Models\Content;

/** @phpstan-import-type DisplayLayer from DisplayBarcodeComposer */
final readonly class BaseRenderSnapshot
{
    /** @param list<DisplayLayer> $layers */
    public function __construct(
        public Content $content,
        public string $png,
        public array $layers,
        public string $hash,
        public ?string $previewPng = null,
        public bool $missingImages = false,
    ) {}
}
